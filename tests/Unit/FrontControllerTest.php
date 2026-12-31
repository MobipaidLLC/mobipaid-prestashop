<?php

// phpcs:ignoreFile

namespace Mobipaid\PrestaShop\Test\Unit;

use Mobipaid\PrestaShop\Security;
use Mobipaid\PrestaShop\Test\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class FrontControllerTest extends TestCase
{
 private const CHECKOUT = 'https://shop.test/order';

 private function run_(string $class): \ModuleFrontController
 {
  $controller = new $class();
  $controller->module = $this->module;
  $controller->context = \Context::getContext();
  $controller->postProcess();

  return $controller;
 }

 private function checkout(): \ModuleFrontController
 {
  \Context::getContext()->cart = new \Cart(42);
  \Shop::$paymentModules = [['name' => 'mobipaid']];

  return $this->run_(\MobipaidPaymentModuleFrontController::class);
 }

 /** Open the return link of cart 42 as its customer. */
 private function open(array $query = []): \ModuleFrontController
 {
  $row = $this->repository->rows[42];
  \Shop::$request = $query + ['id_cart' => '42', 'mp_token' => Security::webhookToken('return-42', 'EUR', 'ps-42', $row['secret_key'])];

  return $this->run_(\MobipaidValidationModuleFrontController::class);
 }

 public function test_checkout_redirects_to_the_payment_page(): void
 {
  $this->apiResponds([200, ['result' => 'success', 'long_url' => 'https://pay.test/x']]);
  $this->checkout();
  $this->assertSame('https://pay.test/x', \Shop::$redirect);
 }

 public function test_checkout_returns_with_the_reason(): void
 {
  $this->apiResponds([400, ['error_field' => 'currency']]);
  $controller = $this->checkout();
  $this->assertSame(self::CHECKOUT, \Shop::$redirect);
  $this->assertStringContainsString('currency is not supported', $controller->errors[0]);

  $this->apiCalls = [];
  \Shop::$tokenValid = false;
  $this->assertStringContainsString('could not start', $this->checkout()->errors[0]);
  $this->assertSame([], $this->apiCalls);
 }

 public function test_return_page_opens_the_order_without_changing_the_payment(): void
 {
  $this->startPayment();
  \Context::getContext()->customer = new \Customer(5);
  $this->open(['status' => 'ACK']);

  $this->assertSame('https://shop.test/order-confirmation?id_cart=42&id_module=82&id_order=142&key=customer-key', \Shop::$redirect);
  $this->assertSame('pending', $this->paymentStatus());
 }

 public static function strangers(): array
 {
  return [
   'guest' => [0, []],
   'other customer' => [6, []],
   'forged token' => [5, ['mp_token' => 'x']],
   'array token' => [5, ['mp_token' => ['x']]],
   'unknown cart' => [5, ['id_cart' => '43']],
   'malformed cart' => [5, ['id_cart' => '42 OR 1=1']],
  ];
 }

 #[DataProvider('strangers')]
 public function test_strangers_cannot_cancel_a_payment(int $customer, array $query): void
 {
  $this->startPayment();
  \Context::getContext()->customer->id = $customer;
  $this->open($query + ['status' => 'cancel']);

  $this->assertSame('https://shop.test/history', \Shop::$redirect);
  $this->assertSame('pending', $this->paymentStatus());
 }

 public function test_cancel_link_cancels_and_restores_the_cart(): void
 {
  $this->startPayment();
  $context = \Context::getContext();
  $context->customer = new \Customer(5);
  $copy = new \Cart(42);
  $copy->id = 43;
  \Shop::$records['Cart'][42]['copy'] = ['success' => true, 'cart' => $copy];

  $controller = $this->open(['status' => 'cancel']);

  $this->assertSame(['canceled', self::CHECKOUT], [$this->paymentStatus(), \Shop::$redirect]);
  $this->assertStringContainsString('You cancelled', $controller->errors[0]);
  $this->assertSame([43, true], [$context->cookie->id_cart, $context->cookie->written]);

  // The restored cart is kept when the link is opened again.
  $context->cookie->written = false;
  $this->open(['status' => 'cancel']);
  $this->assertFalse($context->cookie->written);
 }

 public function test_failed_payment_returns_to_the_checkout_even_when_the_cart_cannot_be_copied(): void
 {
  $this->startPayment();
  $this->module->getProcessor()->apply(42, $this->webhookResult(['status' => 'NOK']));
  \Context::getContext()->customer = new \Customer(5);
  \Shop::$records['Cart'][42]['copy'] = false;

  $this->assertSame(['Mobipaid payment failed.'], $this->open()->errors);
  $this->assertSame(self::CHECKOUT, \Shop::$redirect);
 }

 public function test_webhook_controller_answers_and_cancels_abandoned_payments(): void
 {
  $row = $this->startPayment();
  $this->repository->rows[7] = ['id_cart' => 7, 'status' => 'pending', 'order_reference' => 'REF7'] + $row;
  \Shop::$orders[] = $old = clone \Shop::$orders[0];
  [$old->id, $old->id_cart, $old->reference] = [107, 7, 'REF7'];
  $this->repository->abandoned = [7];
  $_GET = ['id_cart' => '42', 'mp_token' => 'forged'];
  $_POST = ['response' => json_encode($this->webhookResult())];

  $controller = new RecordingWebhookController();
  $controller->module = $this->module;
  $controller->postProcess();
  $this->assertSame('pending', $this->repository->rows[7]['status']);

  $_GET['mp_token'] = Security::webhookToken('42', 'EUR', 'ps-42', $row['secret_key']);
  $controller->postProcess();
  [$_GET, $_POST] = [[], []];

  $this->assertSame([[403, 'Forbidden'], [200, 'OK']], $controller->sent);
  $this->assertSame(['success', 'canceled'], [$this->paymentStatus(), $this->repository->rows[7]['status']]);
  $this->assertSame([null, false], $controller->hooks());
 }
}

/** Webhook controller that records its answers instead of sending them. */
final class RecordingWebhookController extends \MobipaidPaymentResponseModuleFrontController
{
 public array $sent = [];
 protected $input_stream = 'data:,';

 protected function respond(int $status, string $text): void
 {
  $this->sent[] = [$status, $text];
 }

 public function hooks(): array
 {
  return [$this->displayMaintenancePage(), $this->geolocationManagement(null)];
 }
}
