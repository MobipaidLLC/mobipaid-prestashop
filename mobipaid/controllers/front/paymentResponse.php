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
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Receives the payment webhook from Mobipaid.
 *
 * Answers with a status and a fixed text, so
 * no order data is ever sent back.
 *
 * @since 1.0.0
 */
class MobipaidPaymentResponseModuleFrontController extends ModuleFrontController
{
    /**
     * Mobipaid module, set by PrestaShop.
     *
     * @var Mobipaid
     */
    public $module;

    /**
     * Always use https when the store has it.
     *
     * @var bool
     */
    public $ssl = true;

    /**
     * Stream the webhook body is read from.
     * Tests point it at a file.
     *
     * @var string
     */
    protected $input_stream = 'php://input';

    /**
     * Handle the webhook and answer it.
     *
     * Also cancels a few payments that were never finished,
     * because no customer is waiting for this request.
     *
     * @return void
     */
    public function postProcess()
    {
        $limit = Mobipaid\PrestaShop\Webhook::MAX_BODY_BYTES + 1;
        $body = (string) file_get_contents($this->input_stream, false, null, 0, $limit);
        $status = $this->module->getWebhook()->handle($_GET, $_POST, $body, (string) Tools::getRemoteAddr());

        if (200 === $status) {
            $this->module->getProcessor()->cancelAbandoned();
        }

        $this->respond($status, Mobipaid\PrestaShop\Webhook::STATUS_TEXT[$status]);
    }

    /**
     * Accept webhooks while the store is in maintenance mode.
     *
     * Customers may still finish a payment that
     * they started before.
     *
     * @return void
     */
    protected function displayMaintenancePage() {}

    /**
     * Accept webhooks when the store blocks visitors by country.
     *
     * The request comes from Mobipaid,
     * not from the customer.
     *
     * @param mixed $defaultCountry default country
     *
     * @return bool always false, which means no restriction
     */
    protected function geolocationManagement($defaultCountry)
    {
        return false;
    }

    /**
     * Send the answer and stop.
     *
     * PrestaShop would otherwise
     * render a whole page.
     *
     * @param int $status HTTP status code
     * @param string $text response body
     *
     * @return void
     *
     * @codeCoverageIgnore
     */
    protected function respond(int $status, string $text): void
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        echo $text;
        exit;
    }
}
