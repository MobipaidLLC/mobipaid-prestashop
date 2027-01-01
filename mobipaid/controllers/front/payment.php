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
 * Starts a Mobipaid payment for the cart of the customer.
 *
 * Creates the payment link and the order, then
 * sends the customer to the Mobipaid payment page.
 *
 * @since 1.0.0
 */
class MobipaidPaymentModuleFrontController extends ModuleFrontController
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
     * Send the customer to the payment page.
     *
     * The form token, the cart and the customer are checked first;
     * errors are shown on the checkout page.
     *
     * @return void
     */
    public function postProcess()
    {
        $cart = $this->context->cart;
        $customer = new Customer((int) $cart->id_customer);

        $isReady = $this->isTokenValid()
            && Validate::isLoadedObject($customer)
            && $cart->id_address_delivery
            && $cart->id_address_invoice
            && $cart->nbProducts() > 0
            && $this->isModuleAllowed()
            && $this->module->isAvailable($cart);

        if (!$isReady) {
            $this->errors[] = $this->module->text('error_payment_link');
            $this->redirectWithNotifications($this->context->link->getPageLink('order', true));

            return;
        }

        $payment = $this->module->getProcessor()->start($cart, $customer);

        if (null === $payment['url']) {
            $this->errors[] = $this->module->text($payment['error']);
            $this->redirectWithNotifications($this->context->link->getPageLink('order', true));

            return;
        }

        Tools::redirect($payment['url']);
    }

    /**
     * Tell whether PrestaShop offers this module to the customer.
     *
     * Applies the country, group and carrier restrictions
     * set in Payment > Preferences.
     *
     * @return bool true when the module may be used
     */
    private function isModuleAllowed(): bool
    {
        return in_array($this->module->name, array_column(Module::getPaymentModules(), 'name'), true);
    }
}
