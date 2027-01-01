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

use Mobipaid\PrestaShop\AccessKeyCheck;
use Mobipaid\PrestaShop\Logger;
use Mobipaid\PrestaShop\PaymentProcessor;
use Mobipaid\PrestaShop\PaymentRepository;
use Mobipaid\PrestaShop\PosLink;
use Mobipaid\PrestaShop\RefundException;
use Mobipaid\PrestaShop\Security;
use Mobipaid\PrestaShop\Webhook;
use PrestaShop\PrestaShop\Core\Module\Exception\ModuleErrorException;
use PrestaShop\PrestaShop\Core\Payment\PaymentOption;

foreach (
    [
        'AccessKeyCheck',
        'Api',
        'Logger',
        'PaymentProcessor',
        'PaymentRepository',
        'PosLink',
        'RefundException',
        'Security',
        'Webhook',
    ] as $mobipaidClass
) {
    require_once __DIR__ . '/src/' . $mobipaidClass . '.php';
}

/**
 * Mobipaid payment module for PrestaShop.
 *
 * Offers the hosted Mobipaid payment page at checkout, keeps the settings
 * and refunds payments from the PrestaShop order page.
 *
 * @since 1.0.0
 */
class Mobipaid extends PaymentModule
{
    /**
     * Hooks used by the module.
     */
    public const HOOKS = [
        'paymentOptions',
        'displayPaymentReturn',
        'displayAdminOrderMain',
        'actionEmailSendBefore',
        'actionProductCancel',
        'actionObjectOrderSlipAddBefore',
        'actionOrderStatusUpdate',
    ];

    /**
     * Name of the submit button of the settings form.
     */
    private const SUBMIT = 'submitMobipaid';

    /**
     * PrestaShop refund type "product prices, minus the voucher".
     */
    private const REFUND_MINUS_VOUCHER = 1;

    /**
     * PrestaShop refund type "amount of my choice".
     */
    private const REFUND_CHOSEN_AMOUNT = 2;

    /**
     * PrestaShop cancellation type of a standard refund; it always puts products back in stock.
     */
    private const ACTION_STANDARD_REFUND = 1;

    /**
     * Products that PrestaShop put back in stock for the refund in this request.
     *
     * @var array
     */
    private $restocked = [];

    /**
     * Payment records; created on first use.
     *
     * @var PaymentRepository|null
     */
    private $repository;

    /**
     * Set the module details.
     *
     * PrestaShop creates the module on many pages,
     * so nothing is loaded or checked here.
     *
     * @return void
     */
    public function __construct()
    {
        $this->name = 'mobipaid';
        $this->tab = 'payments_gateways';
        $this->version = '1.1.1';
        $this->author = 'Mobipaid';
        $this->module_key = '1569498170f6de365fb2248b7a12cc52';
        $this->ps_versions_compliancy = ['min' => '1.7.8.0', 'max' => '9.99.99'];
        $this->controllers = ['payment', 'paymentResponse', 'validation'];
        $this->currencies = true;
        $this->currencies_mode = 'checkbox';
        $this->need_instance = 0;
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = 'Mobipaid';
        $this->description = $this->l('Receive payments using Mobipaid.');
        $this->confirmUninstall = $this->l('Are you sure you want to delete these details?');
    }

    /**
     * Install the module.
     *
     * Creates the tables and the "Awaiting Mobipaid payment" status; both
     * are reused when the module was installed before.
     *
     * @return bool true when the module was installed
     */
    public function install()
    {
        // @codeCoverageIgnoreStart
        if (!extension_loaded('curl')) {
            $this->_errors[] = $this->l('cURL is required to use this module. Please install the PHP extension cURL.');

            return false;
        }
        // @codeCoverageIgnoreEnd

        return parent::install()
            && $this->getRepository()->createTables()
            && $this->installOrderState()
            && $this->registerHook(self::HOOKS);
    }

    /**
     * Remove the settings of the module.
     *
     * Payment records and the order status stay, because
     * existing orders still use them.
     *
     * @return bool true when the module was uninstalled
     */
    public function uninstall()
    {
        foreach (['TITLE', 'DESCRIPTION', 'ACCESS_KEY', 'ENABLE_LOGGING'] as $key) {
            Configuration::deleteByName('MOBIPAID_' . $key);
        }

        return parent::uninstall();
    }

    /**
     * Create the order status for orders that wait for a payment.
     *
     * An existing Mobipaid status is reused; it never sends an
     * email or counts the order as paid.
     *
     * @return bool true when the status exists
     */
    public function installOrderState(): bool
    {
        $state = new OrderState((int) Configuration::getGlobalValue('MOBIPAID_PAYMENT_STATUS_PENDING'));

        if (Validate::isLoadedObject($state) && !$state->deleted) {
            // 1.0.x created it as a paid status that sends the "payment accepted" email.
            $state->logable = false;
            $state->send_email = false;

            return $state->update();
        }

        $state = new OrderState();
        foreach (Language::getLanguages(false) as $language) {
            $name = $this->l('Awaiting Mobipaid payment', false, $language['locale']);
            $state->name[(int) $language['id_lang']] = html_entity_decode($name, ENT_QUOTES, 'UTF-8');
        }

        $state->module_name = $this->name;
        $state->color = '#34209E';
        $state->send_email = false;
        $state->invoice = false;
        $state->logable = false;
        $state->paid = false;
        $state->hidden = false;
        $state->unremovable = true;

        if (!$state->add()) {
            return false;
        }

        copy(__DIR__ . '/logo.gif', _PS_ORDER_STATE_IMG_DIR_ . (int) $state->id . '.gif');

        return Configuration::updateGlobalValue('MOBIPAID_PAYMENT_STATUS_PENDING', (int) $state->id);
    }

    /**
     * Show and save the settings page.
     *
     * PrestaShop checks the employee's permission and the
     * security token before it calls this method.
     *
     * @return string page HTML
     */
    public function getContent()
    {
        $message = '';

        if (Tools::isSubmit(self::SUBMIT)) {
            $error = $this->saveSettings();
            $message = '' === $error
                ? $this->displayConfirmation($this->l('Settings updated'))
                : $this->displayError($error);
        }

        return $message . $this->renderForm();
    }

    /**
     * Offer Mobipaid at checkout.
     *
     * Hidden until a valid access key is saved, and for
     * currencies that are turned off for this module.
     *
     * @param array $params hook parameters with the cart
     *
     * @return PaymentOption[] the payment option, or an empty list
     */
    public function hookPaymentOptions($params)
    {
        if (!$this->isAvailable($params['cart'])) {
            return [];
        }

        $title = trim((string) Configuration::get('MOBIPAID_TITLE'));
        $description = trim((string) Configuration::get('MOBIPAID_DESCRIPTION'));

        $option = new PaymentOption();
        $option->setModuleName($this->name)
            ->setCallToActionText('' !== $title ? $title : $this->displayName)
            ->setLogo(Media::getMediaPath(__DIR__ . '/views/img/logo.svg'))
            ->setAction($this->getFrontUrl('payment'))
            ->setInputs([
                'token' => ['name' => 'token', 'type' => 'hidden', 'value' => Tools::getToken(false)],
            ]);

        if ('' !== $description) {
            $this->context->smarty->assign('mobipaid_description', $description);
            $option->setAdditionalInformation($this->fetch('module:mobipaid/views/templates/front/payment_infos.tpl'));
        }

        return [$option];
    }

    /**
     * Show the payment result on the order confirmation page.
     *
     * The page can open before the webhook has arrived; the customer
     * then reads that the payment is still being confirmed.
     *
     * @param array $params hook parameters with the order
     *
     * @return string HTML, empty for orders of other modules
     */
    public function hookDisplayPaymentReturn($params)
    {
        $payment = $this->findPayment($params['order'] ?? null);
        if (null === $payment) {
            return '';
        }

        $isPaid = PaymentRepository::SUCCESS === $payment['status'];
        $this->context->smarty->assign([
            'mobipaid_is_paid' => $isPaid,
            'mobipaid_text' => $this->text($isPaid ? 'payment_received' : 'payment_waiting'),
        ]);

        return $this->fetch('module:mobipaid/views/templates/hook/payment_return.tpl');
    }

    /**
     * Show the Mobipaid payment on the order page of the back office.
     *
     * Lists the payment ID, the status and the refunded amount, and
     * warns about a payment that arrived after the cancellation.
     *
     * @param array $params hook parameters with id_order
     *
     * @return string HTML, empty for orders of other modules
     */
    public function hookDisplayAdminOrderMain($params)
    {
        $order = new Order((int) $params['id_order']);
        $payment = $this->findPayment($order);

        if (null === $payment) {
            return '';
        }

        $precision = (int) (new Currency((int) $order->id_currency))->precision;
        $isLate = PaymentRepository::PAID_AFTER_CANCEL === $payment['status'];
        $warning = $isLate ? sprintf($this->text('late_payment'), $payment['payment_id'], $order->reference) : '';

        $this->context->smarty->assign([
            'mobipaid_warning' => $warning,
            'mobipaid_rows' => array_filter([
                $this->l('Status') => $this->text('status_' . ($isLate ? PaymentRepository::SUCCESS : $payment['status'])),
                $this->l('Message') => $payment['message'],
                $this->l('Payment ID') => $payment['payment_id'],
                $this->l('Reference') => $payment['reference'],
                $this->l('Amount') => $this->formatAmount($payment['amount'], $payment['currency'], $precision),
                $this->l('Refunded') => (float) $payment['refunded_amount'] > 0
                    ? $this->formatAmount($payment['refunded_amount'], $payment['currency'], $precision)
                    : '',
            ]),
        ]);

        return $this->display(__FILE__, 'views/templates/hook/admin_order.tpl');
    }

    /**
     * Hold the order confirmation email until the order is paid.
     *
     * Only affects the order that this module is
     * creating at that moment.
     *
     * @param array $params hook parameters of the email
     *
     * @return bool false when PrestaShop must not send the email now
     */
    public function hookActionEmailSendBefore($params)
    {
        return !$this->getProcessor()->holdMail($params);
    }

    /**
     * Remember which products a refund puts back in stock.
     *
     * PrestaShop restocks before it creates the credit slip, so this
     * must be undone when Mobipaid refuses the refund.
     *
     * @param array $params hook parameters with order, id_order_detail, cancel_quantity and action
     *
     * @return void
     */
    public function hookActionProductCancel($params)
    {
        $form = $this->getRefundForm();
        $isRestocked = self::ACTION_STANDARD_REFUND === (int) ($params['action'] ?? 0)
            || !$params['order']->hasBeenDelivered()
            || !empty($form['restock']);

        if ($isRestocked) {
            $this->restocked[(int) $params['id_order_detail']] = (int) $params['cancel_quantity'];
        }
    }

    /**
     * Refund a payment before its credit slip is saved.
     *
     * Covers standard and partial refunds of the back office order page; when Mobipaid
     * refuses, no credit slip is created and the reason is shown.
     *
     * @param array $params hook parameters with the new OrderSlip
     *
     * @return void
     *
     * @throws ModuleErrorException when the refund was refused
     */
    public function hookActionObjectOrderSlipAddBefore($params)
    {
        $slip = $params['object'];
        $order = new Order((int) $slip->id_order);
        $form = $this->getRefundForm();

        // Credit slips imported through the webservice or paid out as a voucher return no money.
        if ($this->name !== $order->module || !$this->isBackOffice() || !empty($form['voucher'])) {
            return;
        }

        $amount = $this->getSlipAmount($slip, $order, (int) ($form['voucher_refund_type'] ?? 0));
        if ($amount <= 0) {
            return;
        }

        try {
            $this->getProcessor()->refund($order, $amount);
        } catch (RefundException $e) {
            $this->undoRestock();
            throw new ModuleErrorException($e->getMessage());
        }
    }

    /**
     * Refund what is left of a payment before an order becomes "Refunded".
     *
     * When Mobipaid refuses, the order keeps its status
     * and PrestaShop shows the reason.
     *
     * @param array $params hook parameters with newOrderStatus and id_order
     *
     * @return void
     *
     * @throws ModuleErrorException when the refund was refused
     */
    public function hookActionOrderStatusUpdate($params)
    {
        if ((int) Configuration::get('PS_OS_REFUND') !== (int) $params['newOrderStatus']->id) {
            return;
        }

        $order = new Order((int) $params['id_order']);
        if ($this->name !== $order->module) {
            return;
        }

        try {
            $this->getProcessor()->refund($order);
        } catch (RefundException $e) {
            throw new ModuleErrorException($e->getMessage());
        }
    }

    /**
     * Tell whether Mobipaid can be used for a cart.
     *
     * Needs an active module, a valid access key and
     * a currency that is turned on for this module.
     *
     * @param Cart $cart cart to pay
     *
     * @return bool true when it may be offered
     */
    public function isAvailable($cart): bool
    {
        if (!$this->active || !Security::isValidAccessKey(Configuration::get('MOBIPAID_ACCESS_KEY'))) {
            return false;
        }

        foreach ((array) $this->getCurrency((int) $cart->id_currency) as $currency) {
            if ((int) $currency['id_currency'] === (int) $cart->id_currency) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the absolute URL of a front controller of this module.
     *
     * Uses https whenever it is
     * turned on for the store.
     *
     * @param string $controller controller name
     * @param array $params URL parameters
     *
     * @return string absolute URL
     */
    public function getFrontUrl(string $controller, array $params = []): string
    {
        return $this->context->link->getModuleLink($this->name, $controller, $params, true);
    }

    /**
     * Get the payment records.
     *
     * Shared by the module, its front
     * controllers and the upgrade script.
     *
     * @return PaymentRepository payment records
     */
    public function getRepository(): PaymentRepository
    {
        if (null === $this->repository) {
            $this->repository = new PaymentRepository();
        }

        return $this->repository;
    }

    /**
     * Get the payment processor.
     *
     * Creates orders, applies results
     * and refunds payments.
     *
     * @return PaymentProcessor payment processor
     */
    public function getProcessor(): PaymentProcessor
    {
        return new PaymentProcessor($this, $this->getRepository(), new Logger());
    }

    /**
     * Get the webhook handler.
     *
     * Used by the paymentResponse
     * front controller.
     *
     * @return Webhook webhook handler
     */
    public function getWebhook(): Webhook
    {
        return new Webhook($this->getRepository(), $this->getProcessor(), new Logger());
    }

    /**
     * Get a translated text of the payment process.
     *
     * All texts stay in this file, because PrestaShop finds
     * translations by the file that contains them.
     *
     * @param string $key text key
     *
     * @return string translated text
     */
    public function text(string $key): string
    {
        // phpcs:disable Generic.Files.LineLength.TooLong -- One literal per text, so PrestaShop finds it.
        $texts = [
            'error_payment_link' => $this->l('We could not start your Mobipaid payment. Please try again or choose another payment method.'),
            'error_currency' => $this->l('We are sorry, this currency is not supported. Please choose another currency or contact us.'),
            'error_access_key' => $this->l('The access key is not a valid Mobipaid access key.'),
            'error_access_key_rejected' => $this->l('Mobipaid rejected the access key: %s'),
            'error_access_key_check' => $this->l('The access key could not be checked with Mobipaid. Please try again later or contact Mobipaid support.'),
            'error_pos_currency' => $this->l('Your Mobipaid POS link does not accept %s. Add the currency to the POS link in your Mobipaid account, then save again.'),
            'error_pos_update' => $this->l('Mobipaid could not add %s to your POS link: %s'),
            'payment_received' => $this->l('Mobipaid has confirmed your payment. Thank you for your purchase!'),
            'payment_waiting' => $this->l('We are waiting for Mobipaid to confirm your payment. This usually takes a few minutes; you can follow it in your order history.'),
            'payment_failed' => $this->l('Mobipaid payment failed.'),
            'payment_canceled' => $this->l('You cancelled the Mobipaid payment. You can try again or choose another payment method.'),
            'refund_no_payment' => $this->l('No successful Mobipaid payment was found to refund for this order.'),
            'refund_failed' => $this->l('Mobipaid could not refund this payment: %s'),
            'refund_too_high' => $this->l('The refund is higher than the amount that is left to refund (%s).'),
            'unknown_error' => $this->l('Unknown error from Mobipaid. Please try again or contact Mobipaid support.'),
            'late_payment' => $this->l('Mobipaid received a payment (payment ID: %1$s) after order #%2$s was cancelled. Refund it in your Mobipaid account, or create a new order for the customer.'),
            'status_pending' => $this->l('Waiting for payment'),
            'status_success' => $this->l('Paid'),
            'status_failed' => $this->l('Failed'),
            'status_canceled' => $this->l('Cancelled'),
            'status_refunded' => $this->l('Refunded'),
        ];
        // phpcs:enable

        return $texts[$key];
    }

    /**
     * Validate and save the settings form.
     *
     * The access key and the POS link are checked with Mobipaid first;
     * an empty access key keeps the key that is already saved.
     *
     * @return string translated error, or an empty string when everything was saved
     */
    private function saveSettings(): string
    {
        $accessKey = trim((string) Tools::getValue('MOBIPAID_ACCESS_KEY'));
        if ('' === $accessKey) {
            $accessKey = (string) Configuration::get('MOBIPAID_ACCESS_KEY');
        }

        $currencies = [];
        foreach (Currency::checkPaymentCurrencies($this->id) ?: [] as $row) {
            $currencies[] = (string) (new Currency((int) $row['id_currency']))->iso_code;
        }

        $error = (new AccessKeyCheck($this))->run($accessKey, PosLink::normalizeCurrencies($currencies));
        if ('' !== $error) {
            return $error;
        }

        Configuration::updateValue('MOBIPAID_TITLE', trim(strip_tags((string) Tools::getValue('MOBIPAID_TITLE'))));
        Configuration::updateValue('MOBIPAID_DESCRIPTION', trim(strip_tags((string) Tools::getValue('MOBIPAID_DESCRIPTION'))));
        Configuration::updateValue('MOBIPAID_ENABLE_LOGGING', (int) (bool) Tools::getValue('MOBIPAID_ENABLE_LOGGING'));
        Configuration::updateValue('MOBIPAID_ACCESS_KEY', $accessKey);

        return '';
    }

    /**
     * Build the settings form.
     *
     * The saved access key is never sent to the browser;
     * the form only tells that there is one.
     *
     * @return string form HTML
     */
    private function renderForm(): string
    {
        $keyHelp = $this->l('API access key from the Mobipaid Merchant Portal. Keys starting with mp_test_ use the sandbox.');
        $hasKey = Security::isValidAccessKey(Configuration::get('MOBIPAID_ACCESS_KEY'));

        if ($hasKey) {
            $keyHelp = $this->l('Saved. Leave blank to keep the current key.') . ' ' . $keyHelp;
        }

        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;

        // A full address with its token: a relative one leads to a missing page on PrestaShop 9.
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', true, [], ['configure' => $this->name]);
        $helper->token = '';
        $helper->default_form_language = (int) $this->context->language->id;

        $helper->submit_action = self::SUBMIT;
        $isLogging = in_array((string) Configuration::get('MOBIPAID_ENABLE_LOGGING'), ['1', 'log_option_yes'], true);

        $helper->fields_value = [
            'MOBIPAID_TITLE' => Tools::getValue('MOBIPAID_TITLE', Configuration::get('MOBIPAID_TITLE')),
            'MOBIPAID_DESCRIPTION' => Tools::getValue('MOBIPAID_DESCRIPTION', Configuration::get('MOBIPAID_DESCRIPTION')),
            'MOBIPAID_ACCESS_KEY' => '',
            'MOBIPAID_ENABLE_LOGGING' => (int) Tools::getValue('MOBIPAID_ENABLE_LOGGING', (int) $isLogging),
        ];

        return $helper->generateForm([['form' => [
            'legend' => ['title' => 'Mobipaid ' . $this->version, 'icon' => 'icon-cogs'],
            'input' => [
                [
                    'type' => 'text',
                    'label' => $this->l('Title'),
                    'name' => 'MOBIPAID_TITLE',
                    'desc' => $this->l('This is the title which the user sees during checkout.'),
                ],
                [
                    'type' => 'text',
                    'label' => $this->l('Description'),
                    'name' => 'MOBIPAID_DESCRIPTION',
                    'desc' => $this->l('This is the description which the user sees during checkout.'),
                ],
                [
                    'type' => 'password',
                    'label' => $this->l('Access Key'),
                    'name' => 'MOBIPAID_ACCESS_KEY',
                    'desc' => $keyHelp,
                    'required' => !$hasKey,
                ],
                [
                    'type' => 'switch',
                    'label' => $this->l('Debug Log'),
                    'name' => 'MOBIPAID_ENABLE_LOGGING',
                    'is_bool' => true,
                    'desc' => $this->l('Write payment details to the PrestaShop logs. Keys, tokens and personal data are redacted.'),
                    'values' => [
                        ['id' => 'mobipaid_log_on', 'value' => 1, 'label' => $this->l('Yes')],
                        ['id' => 'mobipaid_log_off', 'value' => 0, 'label' => $this->l('No')],
                    ],
                ],
            ],
            'submit' => ['title' => $this->l('Save')],
        ]]]);
    }

    /**
     * Get the Mobipaid payment of an order.
     *
     * Orders paid with another module
     * never have one.
     *
     * @param mixed $order order from a hook
     *
     * @return array|null payment row, or null
     */
    private function findPayment($order): ?array
    {
        if (!$order instanceof Order || $this->name !== $order->module) {
            return null;
        }

        return $this->getRepository()->findByOrderReference((string) $order->reference);
    }

    /**
     * Work out how much money a credit slip returns, including tax.
     *
     * The slip of a "product prices, minus the voucher" refund holds the full
     * product total, so the voucher is taken off here.
     *
     * @param OrderSlip $slip new credit slip
     * @param Order $order order of the slip
     * @param int $refundType refund type chosen in the back office
     *
     * @return float amount in the order currency
     */
    private function getSlipAmount($slip, $order, int $refundType): float
    {
        $products = (float) $slip->total_products_tax_incl;
        $shipping = (float) $slip->total_shipping_tax_incl;

        if (self::REFUND_CHOSEN_AMOUNT === $refundType) {
            return (float) $slip->amount + $shipping;
        }

        // For prices shown without tax, PrestaShop has already taken the voucher off this total.
        $isFullTotal = abs((float) $slip->amount - $products) < 0.000001;
        if (self::REFUND_MINUS_VOUCHER === $refundType && $isFullTotal) {
            $products -= (float) $order->total_discounts_tax_incl;
        }

        return $products + $shipping;
    }

    /**
     * Take products out of stock again after a refused refund.
     *
     * Uses the same limit as PrestaShop: products that were
     * put back earlier are not counted twice.
     *
     * @return void
     */
    private function undoRestock(): void
    {
        foreach ($this->restocked as $detailId => $quantity) {
            $detail = new OrderDetail($detailId);
            $restocked = min($quantity, (int) $detail->product_quantity - (int) $detail->product_quantity_reinjected);
            if ($restocked > 0) {
                StockAvailable::updateQuantity(
                    (int) $detail->product_id,
                    (int) $detail->product_attribute_id,
                    -$restocked,
                    (int) $detail->id_shop
                );
            }
        }

        $this->restocked = [];
    }

    /**
     * Get the refund form sent by the back office order page.
     *
     * Only used to read the options restock, voucher
     * and voucher_refund_type.
     *
     * @return array form fields, empty when no refund was submitted
     */
    private function getRefundForm(): array
    {
        $form = Tools::getValue('cancel_product');

        return is_array($form) ? $form : [];
    }

    /**
     * Tell whether this request comes from the back office.
     *
     * The constant is only defined
     * by the admin entry point.
     *
     * @return bool true in the back office
     */
    protected function isBackOffice(): bool
    {
        return defined('_PS_ADMIN_DIR_');
    }

    /**
     * Format an amount with its currency code.
     *
     * The code is shown instead of a symbol,
     * the same way Mobipaid shows it.
     *
     * @param mixed $amount amount
     * @param string $currency currency code (ISO 4217)
     * @param int $precision decimals of the currency
     *
     * @return string amount and currency code
     */
    private function formatAmount($amount, string $currency, int $precision): string
    {
        return number_format((float) $amount, $precision, '.', '') . ' ' . $currency;
    }
}
