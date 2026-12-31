<?php

// phpcs:ignoreFile

namespace Mobipaid\PrestaShop\Test\Unit;

use Mobipaid\PrestaShop\PaymentRepository;
use Mobipaid\PrestaShop\RefundException;
use Mobipaid\PrestaShop\Security;
use Mobipaid\PrestaShop\Test\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ProcessorTest extends TestCase
{
 public function test_start_requests_a_link_and_creates_a_waiting_order(): void
 {
  $row = $this->startPayment();
  $body = json_decode($this->apiCalls[0]['payload'], true);

  $this->assertSame(['ps-42', 'DB', 'EUR', 23.8], [$body['reference'], $body['payment_type'], $body['currency'], $body['amount']]);
  $this->assertSame([
   ['name' => 'Mug', 'sku' => 'demo_11', 'qty' => 2, 'unit_price' => 9.9],
   ['name' => 'Card', 'sku' => '-', 'qty' => 1, 'unit_price' => 4],
  ], $body['cart_items']);
  $webhook = Security::webhookToken('42', 'EUR', 'ps-42', $row['secret_key']);
  $return = Security::webhookToken('return-42', 'EUR', 'ps-42', $row['secret_key']);
  $this->assertSame('https://shop.test/module/mobipaid/paymentResponse?id_cart=42&mp_token=' . $webhook, $body['response_url']);
  $this->assertSame('https://shop.test/module/mobipaid/validation?id_cart=42&mp_token=' . $return, $body['return_url']);
  $this->assertSame($body['return_url'] . '&status=cancel', $body['cancel_url']);
  $this->assertSame(self::AWAITING, \Shop::$orders[0]->current_state);
  $this->assertSame('REF42', $row['order_reference']);
  $this->assertSame([42], $this->repository->locks);
 }

 public function test_order_confirmation_is_held_until_the_payment_is_confirmed(): void
 {
  $this->startPayment();
  $this->assertSame([], \Shop::$mails);
  $this->assertFalse($this->module->getProcessor()->holdMail(['template' => 'order_conf']));

  $this->module->getProcessor()->apply(42, $this->webhookResult());

  $this->assertCount(1, \Shop::$mails);
  $this->assertSame(['order_conf', 'jane@example.test', ['{products}' => '<tr>Mug</tr>']], [\Shop::$mails[0]['template'], \Shop::$mails[0]['to'], \Shop::$mails[0]['vars']]);
  $this->assertNull($this->repository->rows[42]['order_mail']);
 }

 public static function refused_links(): array
 {
  return [
   'currency' => [[400, ['error_field' => 'currency', 'message' => 'no']], 'error_currency'],
   'network error' => [null, 'error_payment_link'],
   'not https' => [[200, ['result' => 'success', 'long_url' => 'http://pay.test/x']], 'error_payment_link'],
  ];
 }

 #[DataProvider('refused_links')]
 public function test_refused_link_leaves_the_cart_without_an_order(?array $response, string $error): void
 {
  $this->apiResponds($response);

  $this->assertSame(['url' => null, 'error' => $error], $this->module->getProcessor()->start(new \Cart(42), new \Customer(5)));
  $this->assertSame([[], []], [\Shop::$orders, $this->repository->rows]);
 }

 public function test_start_stops_when_the_order_exists_or_nothing_can_be_saved(): void
 {
  $this->startPayment();
  $refused = ['url' => null, 'error' => 'error_payment_link'];
  $this->assertSame($refused, $this->module->getProcessor()->start(new \Cart(42), new \Customer(5)));
  $this->assertCount(1, \Shop::$orders);

  \Shop::$orders = [];
  $this->repository->canCreate = false;
  $this->apiResponds([200, ['result' => 'success', 'long_url' => 'https://pay.test/x']]);
  $this->assertSame($refused, $this->module->getProcessor()->start(new \Cart(42), new \Customer(5)));

  $this->repository->locked = true;
  $this->assertSame($refused, $this->module->getProcessor()->start(new \Cart(42), new \Customer(5)));
  $this->assertStringContainsString('another request', $this->log());
 }

 public function test_start_forgets_the_link_when_prestashop_cannot_create_the_order(): void
 {
  \Shop::$fail = ['throw:validate'];
  $this->apiResponds([200, ['result' => 'success', 'long_url' => 'https://pay.test/x']]);

  $this->assertNull($this->module->getProcessor()->start(new \Cart(42), new \Customer(5))['url']);
  $this->assertSame([], $this->repository->rows);
  $this->assertStringContainsString('validate broke', $this->log());
 }

 public function test_success_marks_the_order_paid_once(): void
 {
  $this->startPayment();
  $processor = $this->module->getProcessor();

  $this->assertSame(200, $processor->apply(42, $this->webhookResult()));
  $this->assertSame(200, $processor->apply(42, $this->webhookResult()));
  $this->assertSame(200, $processor->apply(42, $this->webhookResult(['status' => 'NOK'])));

  $this->assertSame([[142, self::PAID, true]], \Shop::$histories);
  $this->assertCount(1, \Shop::$payments['REF42']);
  $this->assertSame(['pay-1', 23.8], [\Shop::$payments['REF42'][0]->transaction_id, \Shop::$payments['REF42'][0]->amount]);
  $this->assertSame(['success', 'pay-1'], [$this->paymentStatus(), $this->repository->rows[42]['payment_id']]);
 }

 public static function mismatches(): array
 {
  return [
   'amount' => [['amount' => '23.79']],
   'currency' => [['currency' => 'USD']],
   'payment id' => [['payment_id' => '../1']],
  ];
 }

 #[DataProvider('mismatches')]
 public function test_result_that_does_not_match_is_refused(array $changes): void
 {
  $this->startPayment();

  $this->assertSame(422, $this->module->getProcessor()->apply(42, $this->webhookResult($changes)));
  $this->assertSame([PaymentRepository::PENDING, []], [$this->paymentStatus(), \Shop::$histories]);
 }

 public function test_failed_payment_can_still_succeed_later(): void
 {
  $this->startPayment();
  $processor = $this->module->getProcessor();

  $processor->apply(42, $this->webhookResult(['status' => 'NOK', 'message' => 'Card declined']));
  $processor->apply(42, $this->webhookResult(['status' => 'NOK', 'message' => 'Card declined']));
  $this->assertSame(['failed', 'Card declined'], [$this->paymentStatus(), $this->repository->rows[42]['message']]);
  $this->assertSame([[142, self::ERROR, true]], \Shop::$histories);

  $processor->apply(42, $this->webhookResult());
  $this->assertSame(['success', ''], [$this->paymentStatus(), $this->repository->rows[42]['message']]);
  $this->assertSame(self::PAID, \Shop::$orders[0]->current_state);
 }

 public function test_payment_after_cancellation_is_recorded_but_the_order_stays_cancelled(): void
 {
  $this->startPayment();
  $processor = $this->module->getProcessor();
  $this->assertTrue($processor->cancel(42));
  $this->assertFalse($processor->cancel(42));
  $this->assertSame([[142, self::CANCELED, false]], \Shop::$histories);

  $processor->apply(42, $this->webhookResult(['status' => 'NOK']));
  $this->assertSame('canceled', $this->paymentStatus());

  $this->assertSame(200, $processor->apply(42, $this->webhookResult()));
  $this->assertSame('paid_after_cancel', $this->paymentStatus());
  $this->assertSame(self::CANCELED, \Shop::$orders[0]->current_state);
  $this->assertCount(1, \Shop::$payments['REF42']);
  $this->assertSame([], \Shop::$mails);
  $this->assertContains([3, 'Mobipaid payment pay-1 received after order REF42 was cancelled'], \Shop::$logs);
 }

 public function test_status_chosen_by_the_merchant_is_kept(): void
 {
  $this->startPayment();
  \Shop::$orders[0]->current_state = 4;
  $manual = new \OrderPayment();
  \Shop::$payments['REF42'] = [$manual];

  $this->module->getProcessor()->apply(42, $this->webhookResult());

  $this->assertSame([4, []], [\Shop::$orders[0]->current_state, \Shop::$histories]);
  $this->assertCount(1, \Shop::$payments['REF42']);
  $this->assertSame('pay-1', $manual->transaction_id);
 }

 public static function broken_saves(): array
 {
  return [['throw:state'], ['history'], ['add_payment']];
 }

 #[DataProvider('broken_saves')]
 public function test_failed_save_answers_500_and_the_retry_finishes_the_order(string $broken): void
 {
  $this->startPayment();
  \Shop::$fail = [$broken];
  $this->assertSame(500, $this->module->getProcessor()->apply(42, $this->webhookResult()));
  $this->assertSame('pending', $this->paymentStatus());

  \Shop::$fail = [];
  $this->assertSame(200, $this->module->getProcessor()->apply(42, $this->webhookResult()));
  $this->assertSame('success', $this->paymentStatus());
  $this->assertCount(1, \Shop::$payments['REF42']);
 }

 public function test_mail_errors_do_not_fail_the_webhook(): void
 {
  $this->startPayment();
  \Shop::$fail = ['status_mail', 'throw:mail'];

  $this->assertSame(200, $this->module->getProcessor()->apply(42, $this->webhookResult()));
  $this->assertStringContainsString('could not send the status email', $this->log());
  $this->assertStringContainsString('could not send the confirmation', $this->log());
 }

 public function test_order_of_another_cart_with_the_same_reference_is_ignored(): void
 {
  $this->startPayment();
  \Shop::$orders[0]->id_cart = 43;

  $this->assertSame(500, $this->module->getProcessor()->apply(42, $this->webhookResult()));
  $this->assertFalse($this->module->getProcessor()->cancel(42));
  $this->assertStringContainsString('the order was not found', $this->log());
 }

 public function test_split_cart_pays_every_order_and_records_one_payment(): void
 {
  $this->startPayment();
  $second = clone \Shop::$orders[0];
  $second->id = 143;
  $second->total_paid_tax_incl = 10.0;
  \Shop::$orders[0]->total_paid_tax_incl = 13.8;
  \Shop::$orders[] = $second;

  $this->module->getProcessor()->apply(42, $this->webhookResult());
  $this->assertSame([[142, self::PAID, true], [143, self::PAID, true]], \Shop::$histories);
  $this->assertCount(1, \Shop::$payments['REF42']);

  $this->apiResponds([200, ['status' => 'refund']]);
  $this->module->getProcessor()->refund($second);
  $this->assertSame(['success', 10.0], [$this->paymentStatus(), $this->repository->rows[42]['refunded_amount']]);
 }

 public function test_abandoned_payments_are_cancelled(): void
 {
  $this->startPayment();
  $this->repository->abandoned = [42];

  $this->module->getProcessor()->cancelAbandoned();

  $this->assertSame(['canceled', self::CANCELED], [$this->paymentStatus(), \Shop::$orders[0]->current_state]);
 }

 public function test_partial_refunds_add_up_to_a_full_refund(): void
 {
  $order = $this->payOrder();
  $processor = $this->module->getProcessor();
  $this->apiCalls = [];
  $this->apiResponds([200, ['status' => 'refund']], [200, ['status' => 'refund']]);

  $processor->refund($order, 10.0);
  $this->assertSame(['success', 10.0], [$this->paymentStatus(), $this->repository->rows[42]['refunded_amount']]);
  $processor->refund($order);
  $this->assertSame(['refunded', 23.8], [$this->paymentStatus(), $this->repository->rows[42]['refunded_amount']]);
  $processor->refund($order);

  $this->assertCount(2, $this->apiCalls);
  $this->assertStringEndsWith('/refunds/pay-1', $this->apiCalls[0]['url']);
  $this->assertSame(['email' => 'jane@example.test', 'amount' => 13.8], json_decode($this->apiCalls[1]['payload'], true));
 }

 public function test_refund_errors_explain_the_reason(): void
 {
  $order = $this->payOrder();
  $this->apiCalls = [];

  $this->assertStringContainsString('(23.80 EUR)', $this->refundError($order, 23.81));
  $this->assertSame([], $this->apiCalls);

  $this->apiResponds([400, ['message' => 'Refund <b>window</b> is over']]);
  $this->assertSame('Mobipaid could not refund this payment: Refund window is over', $this->refundError($order));

  $this->apiResponds(null);
  $this->assertStringContainsString('Unknown error from Mobipaid', $this->refundError($order));

  $this->repository->locked = true;
  $this->assertStringContainsString('Unknown error from Mobipaid', $this->refundError($order));
  $this->assertSame('success', $this->paymentStatus());
 }

 public function test_unpaid_or_unknown_orders_cannot_be_refunded(): void
 {
  $this->startPayment();
  $message = 'No successful Mobipaid payment was found to refund for this order.';

  $this->assertSame($message, $this->refundError(\Shop::$orders[0]));
  $this->assertSame($message, $this->refundError(new \Order()));
 }

 public function test_refund_that_cannot_be_saved_is_not_reported_as_failed(): void
 {
  $order = $this->payOrder();
  $this->repository->canUpdate = false;
  $this->apiResponds([200, ['status' => 'refund']]);

  $this->module->getProcessor()->refund($order);

  $this->assertStringContainsString('Mobipaid refunded 23.8 EUR of payment pay-1, but it could not be saved', $this->log());
 }

 public function test_currency_removed_from_the_store_uses_two_decimals(): void
 {
  $this->startPayment();
  unset(\Shop::$records['Currency'][1]);

  $this->assertSame(200, $this->module->getProcessor()->apply(42, $this->webhookResult()));
 }

 private function refundError(\Order $order, ?float $amount = null): string
 {
  try {
   $this->module->getProcessor()->refund($order, $amount);
  } catch (RefundException $e) {
   return $e->getMessage();
  }
  $this->fail('The refund should have been refused.');
 }
}
