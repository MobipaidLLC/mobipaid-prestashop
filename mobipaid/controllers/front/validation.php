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
 * Brings the customer back from the Mobipaid payment page.
 *
 * Never marks an order as paid: only the
 * signed webhook can do that.
 *
 * @since 1.0.0
 */
class MobipaidValidationModuleFrontController extends ModuleFrontController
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
     * Show the order, or the checkout page for a cancelled or failed payment.
     *
     * The link must carry the token of the payment and
     * belong to the customer who is signed in.
     *
     * @return void
     */
    public function postProcess()
    {
        $cart = $this->getRequestedCart();
        if (null === $cart) {
            Tools::redirect($this->context->link->getPageLink('history', true));

            return;
        }

        $repository = $this->module->getRepository();
        if ('cancel' === Tools::getValue('status')) {
            $this->module->getProcessor()->cancel((int) $cart->id);
        }

        $status = $repository->findByCart((int) $cart->id)['status'];
        $isCanceled = $repository::CANCELED === $status;

        if ($isCanceled || $repository::FAILED === $status) {
            $this->restoreCart($cart);
            $this->errors[] = $this->module->text($isCanceled ? 'payment_canceled' : 'payment_failed');
            $this->redirectWithNotifications($this->context->link->getPageLink('order', true));

            return;
        }

        Tools::redirect($this->context->link->getPageLink('order-confirmation', true, null, [
            'id_cart' => (int) $cart->id,
            'id_module' => (int) $this->module->id,
            'id_order' => (int) Order::getIdByCartId((int) $cart->id),
            'key' => $this->context->customer->secure_key,
        ]));
    }

    /**
     * Get the paid cart when the link is valid for this customer.
     *
     * The token differs from the webhook token, so a customer
     * cannot use this link to confirm a payment.
     *
     * @return Cart|null cart, or null when the link must be refused
     */
    private function getRequestedCart(): ?Cart
    {
        $cartId = Tools::getValue('id_cart');
        $payment = Mobipaid\PrestaShop\Security::isValidId($cartId)
            ? $this->module->getRepository()->findByCart((int) $cartId)
            : null;

        if (null === $payment || '' === $payment['secret_key']) {
            return null;
        }

        $expected = Mobipaid\PrestaShop\Security::webhookToken(
            'return-' . (int) $cartId,
            $payment['currency'],
            $payment['reference'],
            $payment['secret_key']
        );

        $cart = new Cart((int) $cartId);
        $isOwner = (int) $this->context->customer->id > 0
            && (int) $this->context->customer->id === (int) $cart->id_customer;

        return $isOwner && Mobipaid\PrestaShop\Security::verifyWebhookToken(Tools::getValue('mp_token'), $expected)
            ? $cart
            : null;
    }

    /**
     * Put the products of an unpaid order back in the cart.
     *
     * Skipped when the customer has already
     * filled a new cart.
     *
     * @param Cart $cart cart of the unpaid order
     *
     * @return void
     */
    private function restoreCart(Cart $cart): void
    {
        if ((int) $this->context->cart->id && $this->context->cart->nbProducts() > 0) {
            return;
        }

        $copy = $cart->duplicate();
        if (!$copy || !$copy['success']) {
            return;
        }

        $this->context->cart = $copy['cart'];
        $this->context->cookie->__set('id_cart', (int) $copy['cart']->id);

        CartRule::autoAddToCart($this->context);
        $this->context->cookie->write();
    }
}
