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
 * Creates orders for Mobipaid payments and applies their results.
 *
 * The only class that changes an order: every change runs under a lock
 * per cart, so a webhook, a cancel link and a refund never overlap.
 *
 * @since 1.1.0
 */
class PaymentProcessor
{
    /**
     * HTTP status for a processed or ignored result.
     */
    public const RESULT_OK = 200;

    /**
     * HTTP status for a result that does not match the order.
     */
    public const RESULT_MISMATCH = 422;

    /**
     * HTTP status for a result that could not be saved; Mobipaid retries it.
     */
    public const RESULT_ERROR = 500;

    /**
     * Age in seconds after which an unfinished payment is cancelled, to release its stock.
     */
    public const ABANDONED_AFTER = 86400;

    /**
     * Unfinished payments cancelled per webhook.
     */
    private const ABANDONED_LIMIT = 5;

    /**
     * Results after which a payment never changes again through a webhook.
     */
    private const PAID = [
        PaymentRepository::SUCCESS,
        PaymentRepository::PAID_AFTER_CANCEL,
        PaymentRepository::REFUNDED,
    ];

    /**
     * Order confirmation emails held while an order is created; null when no email is held.
     *
     * @var array|null
     */
    private static $held_mails;

    /**
     * Mobipaid module, used for texts and to create orders.
     *
     * @var \Mobipaid
     */
    private $module;

    /**
     * Payment records.
     *
     * @var PaymentRepository
     */
    private $repository;

    /**
     * Writes redacted messages to the PrestaShop logs.
     *
     * @var Logger
     */
    private $logger;

    /**
     * Create the processor.
     *
     * Built by the module, which hands the same
     * objects to its front controllers.
     *
     * @param \Mobipaid $module mobipaid module
     * @param PaymentRepository $repository payment records
     * @param Logger $logger logger
     *
     * @return void
     */
    public function __construct(\Mobipaid $module, PaymentRepository $repository, Logger $logger)
    {
        $this->module = $module;
        $this->repository = $repository;
        $this->logger = $logger;
    }

    /**
     * Create the payment link and the order of a cart.
     *
     * The link comes first, so a refused request leaves the cart untouched; the
     * order then waits for the webhook, and the cart can no longer change.
     *
     * @param \Cart $cart cart to pay
     * @param \Customer $customer customer of the cart
     *
     * @return array{url: ?string, error: string} payment page URL, or null and the text key of the error
     */
    public function start(\Cart $cart, \Customer $customer): array
    {
        $cartId = (int) $cart->id;

        try {
            return $this->repository->withLock($cartId, function () use ($cart, $customer, $cartId): array {
                // A second click: the first request has already created the order.
                if ($cart->orderExists()) {
                    return ['url' => null, 'error' => 'error_payment_link'];
                }

                $link = $this->createLink($cart);
                if (null !== $link['url'] && !$this->createOrder($cart, $customer)) {
                    $this->repository->delete($cartId);

                    return ['url' => null, 'error' => 'error_payment_link'];
                }

                return $link;
            });
        } catch (\Exception $e) {
            $this->logger->error('Mobipaid could not start the payment of cart #' . $cartId . ': ' . $e->getMessage());

            return ['url' => null, 'error' => 'error_payment_link'];
        }
    }

    /**
     * Apply an authenticated payment result to its order.
     *
     * Currency and amount must equal what was requested, and a paid order is
     * never changed again, so repeated webhooks are safe.
     *
     * @param int $cartId cart ID
     * @param array $result normalised result (status, payment_id, currency, amount, message)
     *
     * @return int HTTP status: 200, 422 or 500
     */
    public function apply(int $cartId, array $result): int
    {
        try {
            return $this->repository->withLock($cartId, function () use ($cartId, $result): int {
                return $this->applyLocked($cartId, $result);
            });
        } catch (\Throwable $e) {
            $this->logger->error('Mobipaid could not update the order of cart #' . $cartId . ': ' . $e->getMessage());

            return self::RESULT_ERROR;
        }
    }

    /**
     * Cancel an unpaid order.
     *
     * Used when the customer cancels on the payment page and for payments that
     * were never finished; paid or changed orders are left alone.
     *
     * @param int $cartId cart ID
     *
     * @return bool true when the order was cancelled
     */
    public function cancel(int $cartId): bool
    {
        try {
            return $this->repository->withLock($cartId, function () use ($cartId): bool {
                $payment = $this->repository->findByCart($cartId);
                $open = [PaymentRepository::PENDING, PaymentRepository::FAILED];
                if (null === $payment || !in_array($payment['status'], $open, true)) {
                    return false;
                }

                foreach ($this->getOrders($payment) as $order) {
                    if ($this->isUnpaid($order)) {
                        $this->changeState($order, (int) \Configuration::get('PS_OS_CANCELED'), false);
                    }
                }
                $this->repository->update($cartId, ['status' => PaymentRepository::CANCELED, 'order_mail' => null]);
                $this->logger->info('Mobipaid payment of cart #' . $cartId . ' was cancelled');

                return true;
            });
        } catch (\Throwable $e) {
            $this->logger->error('Mobipaid could not cancel the order of cart #' . $cartId . ': ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Cancel payments that were started more than a day ago and never finished.
     *
     * Releases the stock of customers who closed the payment page; a payment
     * that still arrives later is recorded as paid after cancellation.
     *
     * @return void
     */
    public function cancelAbandoned(): void
    {
        foreach ($this->repository->findAbandonedCarts(self::ABANDONED_AFTER, self::ABANDONED_LIMIT) as $cartId) {
            $this->cancel($cartId);
        }
    }

    /**
     * Refund all or part of the payment of an order.
     *
     * Without an amount everything that is left is refunded; for a cart that was
     * split into several orders, at most the total of the given order.
     *
     * @param \Order $order order to refund
     * @param float|null $amount amount in the order currency, or null for the rest
     *
     * @return void
     *
     * @throws RefundException when Mobipaid did not refund the payment
     */
    public function refund(\Order $order, ?float $amount = null): void
    {
        $payment = $this->repository->findByOrderReference((string) $order->reference);
        if (null === $payment) {
            throw new RefundException($this->module->text('refund_no_payment'));
        }

        $cartId = (int) $payment['id_cart'];
        try {
            $this->repository->withLock($cartId, function () use ($cartId, $order, $amount): void {
                $this->refundLocked($cartId, $order, $amount);
            });
        } catch (RefundException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->logger->error('Mobipaid refund failed for order #' . (int) $order->id . ': ' . $e->getMessage());
            throw new RefundException(sprintf($this->module->text('refund_failed'), $this->module->text('unknown_error')));
        }
    }

    /**
     * Hold the order confirmation email of an order that is not paid yet.
     *
     * PrestaShop sends it as soon as the order exists; it is kept
     * with the payment and sent once Mobipaid confirms it.
     *
     * @param array $params parameters of the actionEmailSendBefore hook
     *
     * @return bool true when the email was held and must not be sent now
     */
    public function holdMail(array $params): bool
    {
        if (null === self::$held_mails || 'order_conf' !== ($params['template'] ?? '')) {
            return false;
        }

        self::$held_mails[] = [
            'id_lang' => (int) $params['idLang'],
            'subject' => (string) $params['subject'],
            'vars' => $params['templateVars'],
            'to' => $params['to'],
            'to_name' => $params['toName'],
            'id_shop' => (int) $params['idShop'],
        ];

        return true;
    }

    /**
     * Create the Mobipaid payment link of a cart and store it.
     *
     * A new secret is stored for every attempt, so only the latest link can
     * update the order; the payment page must be an https URL.
     *
     * @param \Cart $cart cart to pay
     *
     * @return array{url: ?string, error: string} payment page URL, or null and the text key of the error
     */
    private function createLink(\Cart $cart): array
    {
        $cartId = (int) $cart->id;
        $currency = new \Currency((int) $cart->id_currency);
        $iso = strtoupper((string) $currency->iso_code);
        $amount = \Tools::ps_round((float) $cart->getOrderTotal(true, \Cart::BOTH), (int) $currency->precision);
        $reference = 'ps-' . $cartId;
        $secret = Security::generateSecret();
        $returnToken = Security::webhookToken('return-' . $cartId, $iso, $reference, $secret);
        $webhookToken = Security::webhookToken((string) $cartId, $iso, $reference, $secret);
        $return = ['id_cart' => $cartId, 'mp_token' => $returnToken];

        Api::configure(\Configuration::get('MOBIPAID_ACCESS_KEY'));
        $response = Api::generatePosLink([
            'reference' => $reference,
            'payment_type' => 'DB',
            'currency' => $iso,
            'amount' => $amount,
            'cart_items' => $this->getCartItems($cart, (int) $currency->precision),
            'cancel_url' => $this->module->getFrontUrl('validation', $return + ['status' => 'cancel']),
            'return_url' => $this->module->getFrontUrl('validation', $return),
            'response_url' => $this->module->getFrontUrl('paymentResponse', [
                'id_cart' => $cartId,
                'mp_token' => $webhookToken,
            ]),
        ]);
        $this->logger->info('Mobipaid payment link response for cart #' . $cartId, $response);
        $url = $response['body']['long_url'] ?? '';

        if ('success' !== ($response['body']['result'] ?? '') || !Security::isHttpsUrl($url)) {
            $this->logger->warning('Mobipaid payment link failed for cart #' . $cartId, [
                'code' => $response['response']['code'],
                'message' => Security::plainText($response['body']['message'] ?? ''),
            ]);
            $isCurrencyError = 'currency' === ($response['body']['error_field'] ?? '');

            return ['url' => null, 'error' => $isCurrencyError ? 'error_currency' : 'error_payment_link'];
        }

        $isSaved = $this->repository->create($cartId, [
            'reference' => $reference,
            'secret_key' => $secret,
            'currency' => $iso,
            'amount' => $amount,
        ]);

        return $isSaved ? ['url' => $url, 'error' => ''] : ['url' => null, 'error' => 'error_payment_link'];
    }

    /**
     * Build the cart items sent with the payment link.
     *
     * Unit prices include tax and are in the cart currency;
     * a dash is sent for products without a reference.
     *
     * @param \Cart $cart cart to pay
     * @param int $precision decimals of the currency
     *
     * @return array cart items with name, sku, qty and unit_price
     */
    private function getCartItems(\Cart $cart, int $precision): array
    {
        $items = [];
        foreach ($cart->getProducts() as $product) {
            $sku = trim((string) ($product['reference'] ?? ''));
            $items[] = [
                'name' => (string) $product['name'],
                'sku' => '' !== $sku ? $sku : '-',
                'qty' => (int) $product['cart_quantity'],
                'unit_price' => \Tools::ps_round((float) $product['price_wt'], $precision),
            ];
        }

        return $items;
    }

    /**
     * Create the PrestaShop order that waits for the payment.
     *
     * The order confirmation email is held until the payment is confirmed,
     * so customers who never pay do not get one.
     *
     * @param \Cart $cart cart to pay
     * @param \Customer $customer customer of the cart
     *
     * @return bool true when the order exists
     */
    private function createOrder(\Cart $cart, \Customer $customer): bool
    {
        $cartId = (int) $cart->id;
        self::$held_mails = [];

        try {
            $this->module->validateOrder(
                $cartId,
                (int) \Configuration::get('MOBIPAID_PAYMENT_STATUS_PENDING'),
                (float) $cart->getOrderTotal(true, \Cart::BOTH),
                $this->module->displayName,
                null,
                [],
                (int) $cart->id_currency,
                false,
                $customer->secure_key
            );
            $this->repository->update($cartId, [
                'order_reference' => (string) $this->module->currentOrderReference,
                'order_mail' => (string) json_encode(self::$held_mails),
            ]);

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Mobipaid could not create the order of cart #' . $cartId . ': ' . $e->getMessage());

            return false;
        } finally {
            self::$held_mails = null;
        }
    }

    /**
     * Apply a payment result while the payment is locked.
     *
     * Reads the payment again, because another request
     * may have changed it while this one was waiting.
     *
     * @param int $cartId cart ID
     * @param array $result normalised result
     *
     * @return int HTTP status: 200 or 422
     */
    private function applyLocked(int $cartId, array $result): int
    {
        $payment = (array) $this->repository->findByCart($cartId);
        $label = 'cart #' . $cartId;
        $precision = $this->getPrecision($payment['currency']);

        if (
            $payment['currency'] !== $result['currency']
            || !Security::amountsMatch($result['amount'], $payment['amount'], $precision)
        ) {
            $this->logger->warning('Mobipaid webhook rejected for ' . $label . ': amount or currency does not match');

            return self::RESULT_MISMATCH;
        }

        if (in_array($payment['status'], self::PAID, true)) {
            $this->logger->info('Mobipaid webhook ignored for ' . $label . ': order is already paid');

            return self::RESULT_OK;
        }

        $orders = $this->getOrders($payment);
        if ('ACK' !== $result['status']) {
            $this->applyFailure($payment, $orders, $result);

            return self::RESULT_OK;
        }

        if (!Security::isValidPaymentId($result['payment_id'])) {
            $this->logger->warning('Mobipaid webhook rejected for ' . $label . ': missing or malformed payment ID');

            return self::RESULT_MISMATCH;
        }

        $this->applySuccess($payment, $orders, $result['payment_id']);

        return self::RESULT_OK;
    }

    /**
     * Apply a failed payment.
     *
     * An order that is still waiting moves to "Payment error"; the customer
     * may try again on the payment page, and a later success is accepted.
     *
     * @param array $payment payment row
     * @param \Order[] $orders orders of the payment
     * @param array $result normalised result
     *
     * @return void
     */
    private function applyFailure(array $payment, array $orders, array $result): void
    {
        $cartId = (int) $payment['id_cart'];
        $awaiting = (int) \Configuration::get('MOBIPAID_PAYMENT_STATUS_PENDING');

        foreach ($orders as $order) {
            if ($awaiting === (int) $order->current_state) {
                $this->changeState($order, (int) \Configuration::get('PS_OS_ERROR'), true);
            }
        }

        if (PaymentRepository::CANCELED !== $payment['status']) {
            $this->repository->update($cartId, ['status' => PaymentRepository::FAILED, 'message' => $result['message']]);
        }
        $this->logger->info('Mobipaid webhook processed for cart #' . $cartId . ': payment failed');
    }

    /**
     * Apply a successful payment.
     *
     * A cancelled order stays cancelled: the payment is recorded and the merchant decides.
     * The result is saved last, so a retry starts over after a failed update.
     *
     * @param array $payment payment row
     * @param \Order[] $orders orders of the payment
     * @param string $paymentId mobipaid payment ID
     *
     * @return void
     */
    private function applySuccess(array $payment, array $orders, string $paymentId): void
    {
        $cartId = (int) $payment['id_cart'];
        $canceled = (int) \Configuration::get('PS_OS_CANCELED');
        $isCanceled = false;
        foreach ($orders as $order) {
            $isCanceled = $isCanceled || $canceled === (int) $order->current_state;
        }

        $this->recordOrderPayment($orders[0], $paymentId, (string) $payment['amount']);
        foreach ($orders as $order) {
            if (!$isCanceled && $this->isUnpaid($order)) {
                $this->changeState($order, (int) \Configuration::get('PS_OS_PAYMENT'), true);
            }
        }

        $this->repository->update($cartId, [
            'status' => $isCanceled ? PaymentRepository::PAID_AFTER_CANCEL : PaymentRepository::SUCCESS,
            'payment_id' => $paymentId,
            'message' => '',
            'order_mail' => null,
        ]);

        if ($isCanceled) {
            $this->logger->error(
                'Mobipaid payment ' . $paymentId . ' received after order ' . $payment['order_reference'] . ' was cancelled'
            );

            return;
        }

        $this->sendHeldMails($payment);
        $this->logger->info('Mobipaid webhook processed for cart #' . $cartId . ': payment successful');
    }

    /**
     * Record the payment on the order with its Mobipaid payment ID.
     *
     * Skipped when an earlier attempt already recorded it; a payment that PrestaShop
     * added by itself for a manually accepted order gets the ID instead.
     *
     * @param \Order $order first order of the payment
     * @param string $paymentId mobipaid payment ID
     * @param string $amount paid amount, as stored in the database
     *
     * @return void
     *
     * @throws \RuntimeException when the payment could not be saved
     */
    private function recordOrderPayment(\Order $order, string $paymentId, string $amount): void
    {
        $isSaved = null;
        foreach ($order->getOrderPayments() as $orderPayment) {
            if ($paymentId === (string) $orderPayment->transaction_id) {
                return;
            }
            if (null === $isSaved && '' === (string) $orderPayment->transaction_id) {
                $orderPayment->transaction_id = $paymentId;
                $isSaved = $orderPayment->update();
            }
        }

        if (!($isSaved ?? $order->addOrderPayment($amount, $this->module->displayName, $paymentId))) {
            throw new \RuntimeException('the order payment could not be saved');
        }
    }

    /**
     * Move an order to another status.
     *
     * Emails follow the settings of the status; a mail server error is logged only,
     * because the status itself has been saved.
     *
     * @param \Order $order order to change
     * @param int $stateId new order status ID
     * @param bool $notify whether the customer may get the email of the status
     *
     * @return void
     *
     * @throws \RuntimeException when the status could not be saved
     */
    private function changeState(\Order $order, int $stateId, bool $notify): void
    {
        $history = new \OrderHistory();
        $history->id_order = (int) $order->id;
        $history->id_employee = 0;
        $history->changeIdOrderState($stateId, $order, true);

        if ($notify ? $history->addWithemail(true) : $history->add()) {
            return;
        }

        if (!(int) $history->id) {
            throw new \RuntimeException('the status of order #' . (int) $order->id . ' could not be saved');
        }
        $this->logger->warning('Mobipaid could not send the status email of order #' . (int) $order->id);
    }

    /**
     * Send the order confirmation emails held by createOrder().
     *
     * Mail errors are logged and do not fail the webhook,
     * because the payment itself is already saved.
     *
     * @param array $payment payment row
     *
     * @return void
     */
    private function sendHeldMails(array $payment): void
    {
        $mails = json_decode((string) $payment['order_mail'], true);

        foreach (is_array($mails) ? $mails : [] as $mail) {
            try {
                $isSent = \Mail::Send(
                    $mail['id_lang'],
                    'order_conf',
                    $mail['subject'],
                    $mail['vars'],
                    $mail['to'],
                    $mail['to_name'],
                    null,
                    null,
                    null,
                    null,
                    _PS_MAIL_DIR_,
                    false,
                    $mail['id_shop']
                );
            } catch (\Throwable $e) {
                $isSent = false;
            }
            if (!$isSent) {
                $this->logger->warning('Mobipaid could not send the confirmation of order ' . $payment['order_reference']);
            }
        }
    }

    /**
     * Refund a payment while it is locked.
     *
     * The request is sent once: a timeout is reported as a failure, and the
     * merchant checks Mobipaid before trying again.
     *
     * @param int $cartId cart ID
     * @param \Order $order order to refund
     * @param float|null $amount amount to refund, or null for the rest
     *
     * @return void
     *
     * @throws RefundException when Mobipaid did not refund the payment
     */
    private function refundLocked(int $cartId, \Order $order, ?float $amount): void
    {
        $payment = (array) $this->repository->findByCart($cartId);
        if (!in_array($payment['status'], self::PAID, true) || !Security::isValidPaymentId($payment['payment_id'])) {
            throw new RefundException($this->module->text('refund_no_payment'));
        }

        $precision = $this->getPrecision($payment['currency']);
        $left = round((float) $payment['amount'] - (float) $payment['refunded_amount'], $precision);
        if ($left <= 0) {
            return; // Everything is refunded already; PrestaShop only records the change.
        }

        $isSplit = count($this->getOrders($payment)) > 1;
        $rest = $isSplit ? min($left, round((float) $order->total_paid_tax_incl, $precision)) : $left;
        $amount = null === $amount ? $rest : round($amount, $precision);
        if ($amount > $left) {
            throw new RefundException(sprintf($this->module->text('refund_too_high'), number_format($left, $precision, '.', '') . ' ' . $payment['currency']));
        }

        $customer = new \Customer((int) $order->id_customer);
        Api::configure(\Configuration::get('MOBIPAID_ACCESS_KEY'));
        $response = Api::doRefund($payment['payment_id'], ['email' => (string) $customer->email, 'amount' => $amount]);
        $this->logger->info('Mobipaid refund response for order #' . (int) $order->id, $response);

        if ('refund' !== ($response['body']['status'] ?? '')) {
            $this->logger->warning('Mobipaid refund failed for order #' . (int) $order->id, $response);
            $reason = Api::errorMessage($response);
            throw new RefundException(sprintf($this->module->text('refund_failed'), '' !== $reason ? $reason : $this->module->text('unknown_error')));
        }

        $this->saveRefund($payment, $amount, $precision);
    }

    /**
     * Save a refund that Mobipaid has made.
     *
     * A database error is logged only: the money has been returned,
     * so the refund must not be reported as failed.
     *
     * @param array $payment payment row
     * @param float $amount refunded amount
     * @param int $precision decimals of the currency
     *
     * @return void
     */
    private function saveRefund(array $payment, float $amount, int $precision): void
    {
        $refunded = round((float) $payment['refunded_amount'] + $amount, $precision);
        $isComplete = Security::amountsMatch($refunded, $payment['amount'], $precision);

        try {
            $this->repository->update((int) $payment['id_cart'], [
                'refunded_amount' => $refunded,
                'status' => $isComplete ? PaymentRepository::REFUNDED : $payment['status'],
            ]);
        } catch (\Exception $e) {
            $this->logger->error(
                'Mobipaid refunded ' . $amount . ' ' . $payment['currency'] . ' of payment ' . $payment['payment_id']
                    . ', but it could not be saved in PrestaShop: ' . $e->getMessage()
            );
        }
    }

    /**
     * Get the orders of a payment.
     *
     * PrestaShop can split a cart into several orders,
     * for example when products use different carriers.
     *
     * @param array $payment payment row
     *
     * @return \Order[] orders, at least one
     *
     * @throws \RuntimeException when there is no order
     */
    private function getOrders(array $payment): array
    {
        $orders = [];
        foreach (\Order::getByReference((string) $payment['order_reference']) as $order) {
            // References are random, not unique: check the cart too.
            if ($order instanceof \Order && (int) $order->id_cart === (int) $payment['id_cart']) {
                $orders[] = $order;
            }
        }

        if (!$orders) {
            throw new \RuntimeException('the order was not found');
        }

        return $orders;
    }

    /**
     * Tell whether an order still waits for its payment.
     *
     * True for "Awaiting Mobipaid payment" and "Payment error"; a status
     * chosen by the merchant is never overwritten.
     *
     * @param \Order $order order
     *
     * @return bool true when the module may change the status
     */
    private function isUnpaid(\Order $order): bool
    {
        return in_array((int) $order->current_state, [
            (int) \Configuration::get('MOBIPAID_PAYMENT_STATUS_PENDING'),
            (int) \Configuration::get('PS_OS_ERROR'),
        ], true);
    }

    /**
     * Get the number of decimals of a currency.
     *
     * Two decimals are assumed when the currency
     * was removed from the store after the payment.
     *
     * @param string $iso currency code (ISO 4217)
     *
     * @return int number of decimals
     */
    private function getPrecision(string $iso): int
    {
        $currencyId = (int) \Currency::getIdByIsoCode($iso);

        return $currencyId ? (int) (new \Currency($currencyId))->precision : 2;
    }
}
