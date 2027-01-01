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
 * Writes redacted messages to the PrestaShop logs.
 *
 * Shown in Advanced Parameters > Logs; keys, tokens, card numbers
 * and personal data are masked before anything is stored.
 *
 * @since 1.1.0
 */
class Logger
{
    /**
     * PrestaShop log severity of an informational message.
     */
    private const INFO = 1;

    /**
     * PrestaShop log severity of a warning.
     */
    private const WARNING = 2;

    /**
     * PrestaShop log severity of an error.
     */
    private const ERROR = 3;

    /**
     * Write an informational message when the debug log is enabled.
     *
     * Used for the normal payment flow, so a busy store
     * does not fill its log table by default.
     *
     * @param string $message message text
     * @param array $context extra data, redacted before writing
     *
     * @return void
     */
    public function info(string $message, array $context = []): void
    {
        // 1.0.x saved "log_option_yes" instead of 1.
        if (in_array((string) \Configuration::get('MOBIPAID_ENABLE_LOGGING'), ['1', 'log_option_yes'], true)) {
            $this->write(self::INFO, $message, $context);
        }
    }

    /**
     * Write a warning, whether or not the debug log is enabled.
     *
     * Used for rejected webhooks and failed API calls, which
     * the merchant must be able to see after the fact.
     *
     * @param string $message message text
     * @param array $context extra data, redacted before writing
     *
     * @return void
     */
    public function warning(string $message, array $context = []): void
    {
        $this->write(self::WARNING, $message, $context);
    }

    /**
     * Write an error, whether or not the debug log is enabled.
     *
     * Used when an order could not be updated or needs the
     * merchant, such as a payment for a cancelled order.
     *
     * @param string $message message text
     * @param array $context extra data, redacted before writing
     *
     * @return void
     */
    public function error(string $message, array $context = []): void
    {
        $this->write(self::ERROR, $message, $context);
    }

    /**
     * Store one redacted log line.
     *
     * Duplicates are allowed, because PrestaShop would
     * otherwise drop a repeated warning.
     *
     * @param int $severity prestaShop log severity
     * @param string $message message text
     * @param array $context extra data
     *
     * @return void
     */
    private function write(int $severity, string $message, array $context): void
    {
        $line = (string) Security::redact($message);

        if ([] !== $context) {
            $line .= ' ' . json_encode(Security::redact($context), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        \PrestaShopLogger::addLog($line, $severity, null, null, null, true);
    }
}
