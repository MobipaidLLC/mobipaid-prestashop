<?php

// phpcs:ignoreFile

namespace Mobipaid\PrestaShop\Test\Unit;

use Mobipaid\PrestaShop\PaymentProcessor;
use Mobipaid\PrestaShop\PaymentRepository;
use Mobipaid\PrestaShop\Test\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PrestaShop\PrestaShop\Core\Module\Exception\ModuleErrorException;

final class ModuleTest extends TestCase
{
 /** Module that runs as if the request came from the back office. */
 private function backOffice(): \Mobipaid
 {
  $module = new class() extends \Mobipaid {
   protected function isBackOffice(): bool
   {
    return true;
   }
  };
  (new \ReflectionProperty(\Mobipaid::class, 'repository'))->setValue($module, $this->repository);

  return $module;
 }

 private function slip(array $values): \OrderSlip
 {
  $slip = new \OrderSlip();
  foreach ($values + ['id_order' => 142] as $name => $value) {
   $slip->$name = $value;
  }

  return $slip;
 }

 private function save(array $fields): string
 {
  \Shop::$request = $fields + [(new \ReflectionClassConstant(\Mobipaid::class, 'SUBMIT'))->getValue() => '1'];

  return $this->module->getContent();
 }

 /** A relative address breaks on PrestaShop 9, where the page is at .../action/configure/mobipaid. */
 public function test_settings_form_posts_to_a_full_admin_address(): void
 {
  $this->module->getContent();
  $this->assertSame('https://shop.test/admin/index.php?controller=AdminModules&configure=mobipaid&token=admin-token', \Shop::$assigned['action']);
 }

 /** PHP 8.2 warns about properties that no class declares; PHP 9 stops with an error. */
 public function test_module_sets_only_declared_properties(): void
 {
  $dynamic = array_filter((new \ReflectionObject($this->module))->getProperties(), static fn($property) => !$property->isDefault());
  $this->assertSame([], array_map(static fn($property) => $property->getName(), array_values($dynamic)));
 }

 public function test_install_creates_tables_status_and_hooks(): void
 {
  unset(\Shop::$config['MOBIPAID_PAYMENT_STATUS_PENDING']);

  $this->assertTrue($this->module->install());

  $state = \Shop::$states[0];
  $this->assertSame(['tables'], $this->repository->installed);
  $this->assertSame(\Mobipaid::HOOKS, $this->module->registered);
  $this->assertSame([false, false, false, false], [$state->logable, $state->paid, $state->send_email, $state->invoice]);
  $this->assertSame([1, 2], array_keys($state->name));
  $this->assertSame(19, \Shop::$config['MOBIPAID_PAYMENT_STATUS_PENDING']);
  $this->assertFileExists(_PS_ORDER_STATE_IMG_DIR_ . '19.gif');
 }

 public function test_install_repairs_the_paid_status_of_1_0(): void
 {
  \Shop::$records['OrderState'][19] = ['deleted' => false];

  $this->assertTrue($this->module->installOrderState());
  $this->assertSame([19, false, false], [\Shop::$states[0]->id, \Shop::$states[0]->logable, \Shop::$states[0]->send_email]);
 }

 public function test_install_fails_when_the_status_cannot_be_created(): void
 {
  \Shop::$fail = ['order_state'];

  $this->assertFalse($this->module->install());
 }

 public function test_uninstall_removes_settings_but_keeps_the_order_status(): void
 {
  $this->assertTrue($this->module->uninstall());
  $this->assertArrayNotHasKey('MOBIPAID_ACCESS_KEY', \Shop::$config);
  $this->assertArrayHasKey('MOBIPAID_PAYMENT_STATUS_PENDING', \Shop::$config);
 }

 public function test_settings_form_never_shows_the_saved_key(): void
 {
  $this->assertSame('<form>', $this->module->getContent());
  $this->assertStringNotContainsString('mp_test_validkey', (string)json_encode([\Shop::$assigned['form'], \Shop::$assigned['values']]));
  $this->assertFalse(\Shop::$assigned['form']['input'][2]['required']);
 }

 public function test_settings_are_checked_with_mobipaid_and_saved_without_html(): void
 {
  $this->apiResponds([200, ['fixed_price' => ['currency' => ['EUR']], 'currency' => ['EUR']]], [200, []]);

  $page = $this->save(['MOBIPAID_TITLE' => ' <b>Card</b> ', 'MOBIPAID_DESCRIPTION' => 'Pay', 'MOBIPAID_ACCESS_KEY' => 'mp_live_newkey1', 'MOBIPAID_ENABLE_LOGGING' => '0']);

  $this->assertStringContainsString('<ok>', $page);
  $this->assertSame(['Card', 'Pay', 'mp_live_newkey1', 0], [\Shop::$config['MOBIPAID_TITLE'], \Shop::$config['MOBIPAID_DESCRIPTION'], \Shop::$config['MOBIPAID_ACCESS_KEY'], \Shop::$config['MOBIPAID_ENABLE_LOGGING']]);
 }

 public function test_empty_key_keeps_the_saved_one_and_refused_key_saves_nothing(): void
 {
  $this->apiResponds([401, ['message' => 'Unauthorized']]);
  $page = $this->save(['MOBIPAID_TITLE' => 'New', 'MOBIPAID_ACCESS_KEY' => '']);

  $this->assertStringContainsString('Mobipaid rejected the access key: Unauthorized', $page);
  $this->assertContains('Authorization: Bearer mp_test_validkey', $this->apiCalls[0]['headers']);
  $this->assertArrayNotHasKey('MOBIPAID_TITLE', \Shop::$config);
 }

 public function test_checkout_option_uses_the_saved_texts(): void
 {
  $option = $this->module->hookPaymentOptions(['cart' => new \Cart(42)])[0];
  $this->assertSame('Mobipaid', $option->values['CallToActionText']);
  $this->assertArrayNotHasKey('AdditionalInformation', $option->values);

  \Shop::$config['MOBIPAID_TITLE'] = 'Card or EFT';
  \Shop::$config['MOBIPAID_DESCRIPTION'] = 'Pay online';
  $option = $this->module->hookPaymentOptions(['cart' => new \Cart(42)])[0];
  $this->assertSame('Card or EFT', $option->values['CallToActionText']);
  $this->assertSame('Pay online', \Shop::$assigned['mobipaid_description']);
  $this->assertSame('https://shop.test/module/mobipaid/payment', $option->values['Action']);
  $this->assertSame('form-token', $option->values['Inputs']['token']['value']);
 }

 /** Empty space around the logo pushes it away from the radio button and the title. */
 public function test_checkout_logo_is_as_tall_as_a_line_of_text(): void
 {
  $logo = $this->module->hookPaymentOptions(['cart' => new \Cart(42)])[0]->values['Logo'];
  $svg = simplexml_load_file(dirname(__DIR__, 2) . str_replace('/modules', '', $logo));

  $this->assertLessThanOrEqual(24, (int)$svg['height']);
  $this->assertLessThanOrEqual(48, (int)$svg['width']);
 }

 public function test_checkout_option_is_hidden_without_key_or_currency(): void
 {
  \Shop::$currencies = [['id_currency' => 2]];
  $this->assertSame([], $this->module->hookPaymentOptions(['cart' => new \Cart(42)]));

  \Shop::$currencies = [['id_currency' => 1]];
  \Shop::$config['MOBIPAID_ACCESS_KEY'] = 'wrong';
  $this->assertSame([], $this->module->hookPaymentOptions(['cart' => new \Cart(42)]));
 }

 public function test_confirmation_page_tells_whether_the_payment_arrived(): void
 {
  $this->startPayment();
  $this->module->hookDisplayPaymentReturn(['order' => \Shop::$orders[0]]);
  $this->assertFalse(\Shop::$assigned['mobipaid_is_paid']);

  $this->module->getProcessor()->apply(42, $this->webhookResult());
  $this->module->hookDisplayPaymentReturn(['order' => \Shop::$orders[0]]);
  $this->assertTrue(\Shop::$assigned['mobipaid_is_paid']);
  $this->assertSame('', $this->module->hookDisplayPaymentReturn([]));
 }

 public function test_admin_panel_shows_the_payment_and_warns_about_late_payments(): void
 {
  $order = $this->payOrder();
  $this->module->hookDisplayAdminOrderMain(['id_order' => $order->id]);
  $this->assertSame(['Status' => 'Paid', 'Payment ID' => 'pay-1', 'Reference' => 'ps-42', 'Amount' => '23.80 EUR'], \Shop::$assigned['mobipaid_rows']);
  $this->assertSame('', \Shop::$assigned['mobipaid_warning']);

  $this->repository->update(42, ['status' => PaymentRepository::PAID_AFTER_CANCEL, 'refunded_amount' => 3.5]);
  $this->module->hookDisplayAdminOrderMain(['id_order' => $order->id]);
  $this->assertStringContainsString('(payment ID: pay-1) after order #REF42 was cancelled', \Shop::$assigned['mobipaid_warning']);
  $this->assertSame('3.50 EUR', \Shop::$assigned['mobipaid_rows']['Refunded']);

  \Shop::$records['Order'][142]['module'] = 'ps_wirepayment';
  $this->assertSame('', $this->module->hookDisplayAdminOrderMain(['id_order' => $order->id]));
 }

 public function test_email_of_other_orders_is_not_held(): void
 {
  $this->assertTrue($this->module->hookActionEmailSendBefore(['template' => 'order_conf']));
 }

 public static function slips(): array
 {
  $full = ['amount' => 23.8, 'total_products_tax_incl' => 23.8];

  return [
   'products' => [['amount' => 10.0, 'total_products_tax_incl' => 10.0], [], 10.0],
   'products and shipping' => [['amount' => 10.0, 'total_products_tax_incl' => 10.0, 'total_shipping_tax_incl' => 2.0], [], 12.0],
   'minus the voucher' => [$full, ['voucher_refund_type' => '1'], 20.8],
   'voucher already taken off' => [['amount' => 17.0, 'total_products_tax_incl' => 20.8], ['voucher_refund_type' => '1'], 20.8],
   'chosen amount' => [['amount' => 5.0, 'total_products_tax_incl' => 23.8], ['voucher_refund_type' => '2'], 5.0],
  ];
 }

 #[DataProvider('slips')]
 public function test_credit_slip_refunds_the_right_amount(array $slip, array $form, float $expected): void
 {
  $this->payOrder();
  \Shop::$records['Order'][142]['total_discounts_tax_incl'] = 3.0;
  \Shop::$request = ['cancel_product' => $form];
  $this->apiResponds([200, ['status' => 'refund']]);
  $this->apiCalls = [];

  $this->backOffice()->hookActionObjectOrderSlipAddBefore(['object' => $this->slip($slip)]);

  $this->assertEqualsWithDelta($expected, json_decode($this->apiCalls[0]['payload'], true)['amount'], 0.0001);
 }

 public function test_slips_that_return_no_money_do_not_call_mobipaid(): void
 {
  $this->payOrder();
  $this->apiCalls = [];
  $slip = ['object' => $this->slip(['amount' => 5.0, 'total_products_tax_incl' => 5.0])];

  $this->module->hookActionObjectOrderSlipAddBefore($slip);
  $this->backOffice()->hookActionObjectOrderSlipAddBefore(['object' => $this->slip([])]);
  \Shop::$request = ['cancel_product' => ['voucher' => '1']];
  $this->backOffice()->hookActionObjectOrderSlipAddBefore($slip);
  \Shop::$request = [];
  \Shop::$records['Order'][142]['module'] = 'ps_wirepayment';
  $this->backOffice()->hookActionObjectOrderSlipAddBefore($slip);

  $this->assertSame([], $this->apiCalls);
 }

 public function test_refused_refund_stops_the_slip_and_takes_the_stock_back(): void
 {
  $order = $this->payOrder();
  \Shop::$delivered = true;
  \Shop::$records['OrderDetail'] = [
   8 => ['product_id' => 6, 'product_attribute_id' => 3, 'product_quantity' => 3, 'product_quantity_reinjected' => 1],
   9 => ['product_id' => 7, 'product_quantity' => 1, 'product_quantity_reinjected' => 1],
  ];
  $module = $this->backOffice();
  $module->hookActionProductCancel(['order' => $order, 'id_order_detail' => 10, 'cancel_quantity' => 1, 'action' => 1]);
  \Shop::$request = ['cancel_product' => ['restock' => '1']];
  $module->hookActionProductCancel(['order' => $order, 'id_order_detail' => 8, 'cancel_quantity' => 3, 'action' => 1]);
  $module->hookActionProductCancel(['order' => $order, 'id_order_detail' => 9, 'cancel_quantity' => 1, 'action' => 1]);
  $this->apiResponds([400, ['message' => 'Refund window is over']]);

  try {
   $module->hookActionObjectOrderSlipAddBefore(['object' => $this->slip(['amount' => 5.0, 'total_products_tax_incl' => 5.0])]);
   $this->fail('The credit slip should have been stopped.');
  } catch (ModuleErrorException $e) {
   $this->assertStringContainsString('Refund window is over', $e->getMessage());
  }
  $this->assertSame([[6, 3, -2, 1]], \Shop::$stock);
 }

 public function test_refunded_status_refunds_the_payment(): void
 {
  $order = $this->payOrder();
  $this->apiCalls = [];
  $change = static fn(int $state): array => ['id_order' => $order->id, 'newOrderStatus' => (object)['id' => $state]];

  $this->module->hookActionOrderStatusUpdate($change(4));
  \Shop::$records['Order'][142]['module'] = 'ps_wirepayment';
  $this->module->hookActionOrderStatusUpdate($change(self::REFUNDED));
  $this->assertSame([], $this->apiCalls);

  \Shop::$records['Order'][142]['module'] = 'mobipaid';
  $this->apiResponds([200, ['status' => 'refund']], [400, ['message' => 'no']]);
  $this->module->hookActionOrderStatusUpdate($change(self::REFUNDED));
  $this->assertSame('refunded', $this->paymentStatus());

  $this->repository->update(42, ['status' => 'success', 'refunded_amount' => 0]);
  $this->expectException(ModuleErrorException::class);
  $this->module->hookActionOrderStatusUpdate($change(self::REFUNDED));
 }

 public function test_services_are_created_when_needed(): void
 {
  $module = new \Mobipaid();
  $this->assertSame($module->getRepository(), $module->getRepository());
  $this->assertInstanceOf(PaymentProcessor::class, $module->getProcessor());
 }
}
