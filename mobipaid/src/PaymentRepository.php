<?php

/**
 * Copyright © Mobipaid.
 *
 * Licensed under the GNU General Public License v3.0 or later; see LICENSE.
 *
 * @author    Mobipaid <info@mobipaid.com>
 * @copyright Mobipaid
 * @license   https://www.gnu.org/licenses/gpl-3.0.html GPL-3.0-or-later
 */

namespace Mobipaid\PrestaShop;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Reads and writes the Mobipaid tables.
 *
 * One row per cart holds the payment link, its secret and the result;
 * failed webhook attempts are counted per IP in a second table.
 *
 * @since 1.1.0
 */
class PaymentRepository
{
    /**
     * Payment table, without the PrestaShop prefix.
     */
    public const TABLE = 'mobipaid_payment';

    /**
     * Table of failed webhook attempts, without the PrestaShop prefix.
     */
    public const RATE_LIMIT_TABLE = 'mobipaid_rate_limit';

    /**
     * The customer has not paid yet.
     */
    public const PENDING = 'pending';

    /**
     * Mobipaid confirmed the payment.
     */
    public const SUCCESS = 'success';

    /**
     * Mobipaid reported a failed payment; the customer may still try again.
     */
    public const FAILED = 'failed';

    /**
     * The customer cancelled, or never finished, the payment.
     */
    public const CANCELED = 'canceled';

    /**
     * Mobipaid confirmed the payment after the order was cancelled.
     */
    public const PAID_AFTER_CANCEL = 'paid_after_cancel';

    /**
     * The whole payment was refunded.
     */
    public const REFUNDED = 'refunded';

    /**
     * Seconds to wait for another request that handles the same payment.
     */
    private const LOCK_TIMEOUT = 15;

    /**
     * Create the module tables when they do not exist yet.
     *
     * Safe to run again on reinstall and upgrade;
     * existing payment records are kept.
     *
     * @return bool true when both tables exist
     */
    public function createTables(): bool
    {
        $options = ' ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8mb4';

        return \Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . self::TABLE . '` (
    `id_mobipaid_payment` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `id_cart` INT UNSIGNED NOT NULL,
    `order_reference` VARCHAR(64) NOT NULL DEFAULT \'\',
    `reference` VARCHAR(64) NOT NULL DEFAULT \'\',
    `secret_key` VARCHAR(64) NOT NULL DEFAULT \'\',
    `payment_id` VARCHAR(64) NOT NULL DEFAULT \'\',
    `currency` CHAR(3) NOT NULL,
    `amount` DECIMAL(20,6) NOT NULL,
    `refunded_amount` DECIMAL(20,6) NOT NULL DEFAULT 0,
    `status` VARCHAR(20) NOT NULL,
    `message` VARCHAR(255) NOT NULL DEFAULT \'\',
    `order_mail` MEDIUMTEXT NULL,
    `date_add` DATETIME NOT NULL,
    `date_upd` DATETIME NOT NULL,
    PRIMARY KEY (`id_mobipaid_payment`),
    UNIQUE KEY `id_cart` (`id_cart`),
    KEY `order_reference` (`order_reference`),
    KEY `status_date` (`status`, `date_add`)
   )' . $options
        ) && \Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . self::RATE_LIMIT_TABLE . '` (
    `ip_hash` CHAR(64) NOT NULL,
    `failures` INT UNSIGNED NOT NULL,
    `expires` INT UNSIGNED NOT NULL,
    PRIMARY KEY (`ip_hash`),
    KEY `expires` (`expires`)
   )' . $options
        );
    }

    /**
     * Copy the payments of module version 1.0.x into the new table.
     *
     * Refunds were not recorded before, so they are taken from the order status and
     * the credit slips; the old table is kept as it is.
     *
     * @return bool true when there was nothing to copy or the copy worked
     */
    public function importLegacyPayments(): bool
    {
        if (!\Db::getInstance()->executeS("SHOW TABLES LIKE 'mobipaid\\_order\\_ref'")) {
            return true;
        }

        $isRefunded = 'o.`current_state` = ' . (int) \Configuration::get('PS_OS_REFUND');
        $slips = '(SELECT SUM(s.`total_products_tax_incl` + s.`total_shipping_tax_incl`) FROM `' . _DB_PREFIX_
            . 'order_slip` s WHERE s.`id_order` = o.`id_order`)';

        return \Db::getInstance()->execute(
            'INSERT IGNORE INTO `' . _DB_PREFIX_ . self::TABLE . '`
    (`id_cart`, `order_reference`, `reference`, `payment_id`, `currency`, `amount`, `refunded_amount`, `status`,
    `date_add`, `date_upd`)
   SELECT o.`id_cart`, o.`reference`, r.`transaction_id`, r.`payment_id`, r.`currency`, r.`amount`,
    IF(' . $isRefunded . ', r.`amount`, LEAST(r.`amount`, COALESCE(' . $slips . ', 0))),
    IF(' . $isRefunded . ", '" . self::REFUNDED . "', '" . self::SUCCESS . "'),
    o.`date_add`, o.`date_upd`
   FROM `mobipaid_order_ref` r
   INNER JOIN `" . _DB_PREFIX_ . "orders` o ON o.`id_order` = r.`order_id`
   WHERE r.`payment_id` <> ''"
        );
    }

    /**
     * Get the payment of a cart.
     *
     * Read from the main database without the query cache,
     * so a result saved a moment ago is always seen.
     *
     * @param int $cartId cart ID
     *
     * @return array|null payment row, or null
     */
    public function findByCart(int $cartId): ?array
    {
        return $this->findOne('`id_cart` = ' . $cartId);
    }

    /**
     * Get the payment of an order.
     *
     * PrestaShop can split a cart into several orders; they
     * share one order reference and one payment.
     *
     * @param string $orderReference prestaShop order reference
     *
     * @return array|null payment row, or null
     */
    public function findByOrderReference(string $orderReference): ?array
    {
        return '' === $orderReference ? null : $this->findOne("`order_reference` = '" . pSQL($orderReference) . "'");
    }

    /**
     * Store a new payment link.
     *
     * Replaces the row of an earlier attempt for the same cart,
     * so only the latest payment link can update the order.
     *
     * @param int $cartId cart ID
     * @param array $data reference, secret_key, currency and amount
     *
     * @return bool true when it was saved
     */
    public function create(int $cartId, array $data): bool
    {
        $now = date('Y-m-d H:i:s');

        return \Db::getInstance()->insert(self::TABLE, [
            'id_cart' => $cartId,
            'reference' => pSQL($data['reference']),
            'secret_key' => pSQL($data['secret_key']),
            'currency' => pSQL($data['currency']),
            'amount' => (float) $data['amount'],
            'status' => self::PENDING,
            'date_add' => $now,
            'date_upd' => $now,
        ], false, false, \Db::REPLACE);
    }

    /**
     * Change columns of a payment.
     *
     * Every value is escaped; HTML is kept, because the held
     * order confirmation email contains it.
     *
     * @param int $cartId cart ID
     * @param array $data column values; null is stored as NULL
     *
     * @return void
     *
     * @throws \RuntimeException when the row could not be saved
     */
    public function update(int $cartId, array $data): void
    {
        $values = ['date_upd' => date('Y-m-d H:i:s')];
        foreach ($data as $column => $value) {
            $values[$column] = null === $value ? ['type' => 'sql', 'value' => 'NULL'] : pSQL((string) $value, true);
        }

        if (!\Db::getInstance()->update(self::TABLE, $values, '`id_cart` = ' . $cartId, 0, false, false)) {
            throw new \RuntimeException('the Mobipaid payment record could not be saved');
        }
    }

    /**
     * Delete the payment of a cart.
     *
     * Used when PrestaShop could not create the order,
     * so the customer was never sent to Mobipaid.
     *
     * @param int $cartId cart ID
     *
     * @return void
     */
    public function delete(int $cartId): void
    {
        \Db::getInstance()->delete(self::TABLE, '`id_cart` = ' . $cartId, 0, false);
    }

    /**
     * List carts whose payment was started long ago and never finished.
     *
     * Limited, so cleaning up after a busy day is spread
     * over several requests.
     *
     * @param int $olderThan age in seconds
     * @param int $limit maximum number of carts
     *
     * @return int[] cart IDs
     */
    public function findAbandonedCarts(int $olderThan, int $limit): array
    {
        $rows = \Db::getInstance()->executeS(
            'SELECT `id_cart` FROM `' . _DB_PREFIX_ . self::TABLE . "` WHERE `status` = '" . self::PENDING
                . "' AND `date_add` < '" . date('Y-m-d H:i:s', time() - $olderThan) . "' ORDER BY `date_add` LIMIT " . $limit,
            true,
            false
        );

        return array_map('intval', array_column(is_array($rows) ? $rows : [], 'id_cart'));
    }

    /**
     * Run a task while no other request handles the same payment.
     *
     * A webhook, a cancel link and a refund can arrive together; the MySQL lock
     * is released by the server too when PHP stops halfway.
     *
     * @param int $cartId cart ID
     * @param callable $task task to run
     *
     * @return mixed return value of the task
     *
     * @throws \RuntimeException when the lock is not free in time
     */
    public function withLock(int $cartId, callable $task)
    {
        $name = "'" . pSQL(substr(_DB_NAME_, 0, 40) . '.mobipaid.' . $cartId) . "'";

        if (1 !== (int) \Db::getInstance()->getValue('SELECT GET_LOCK(' . $name . ', ' . self::LOCK_TIMEOUT . ')', false)) {
            throw new \RuntimeException('another request is still handling this payment');
        }

        try {
            return $task();
        } finally {
            \Db::getInstance()->getValue('SELECT RELEASE_LOCK(' . $name . ')', false);
        }
    }

    /**
     * Tell whether an IP has reached its webhook failure limit.
     *
     * Failures are counted in the database, so they are shared
     * by every PHP worker and need no cache server.
     *
     * @param string $clientIp client IP address
     * @param int $maxFailures failures allowed within the window
     *
     * @return bool true when the request must be refused
     */
    public function isRateLimited(string $clientIp, int $maxFailures): bool
    {
        $failures = (int) \Db::getInstance()->getValue(
            'SELECT `failures` FROM `' . _DB_PREFIX_ . self::RATE_LIMIT_TABLE . "` WHERE `ip_hash` = '"
                . hash('sha256', $clientIp) . "' AND `expires` > " . time(),
            false
        );

        return $failures >= $maxFailures;
    }

    /**
     * Record one failed webhook attempt for an IP.
     *
     * The window restarts with each failure, so a client that keeps
     * failing stays blocked; expired rows are removed first.
     *
     * @param string $clientIp client IP address
     * @param int $window length of the window in seconds
     *
     * @return void
     */
    public function recordFailure(string $clientIp, int $window): void
    {
        $table = '`' . _DB_PREFIX_ . self::RATE_LIMIT_TABLE . '`';
        $expires = time() + $window;

        \Db::getInstance()->execute('DELETE FROM ' . $table . ' WHERE `expires` <= ' . time(), false);
        \Db::getInstance()->execute(
            'INSERT INTO ' . $table . " (`ip_hash`, `failures`, `expires`) VALUES ('" . hash('sha256', $clientIp) . "', 1, "
                . $expires . ') ON DUPLICATE KEY UPDATE `failures` = `failures` + 1, `expires` = ' . $expires,
            false
        );
    }

    /**
     * Get one payment row.
     *
     * The condition is built by this class only,
     * from integers and escaped strings.
     *
     * @param string $where SQL condition
     *
     * @return array|null payment row, or null
     */
    private function findOne(string $where): ?array
    {
        $row = \Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE ' . $where . ' ORDER BY `id_mobipaid_payment` DESC',
            false
        );

        return is_array($row) && $row ? $row : null;
    }
}
