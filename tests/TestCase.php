<?php

// phpcs:ignoreFile

namespace Mobipaid\PrestaShop\Test;

use Mobipaid\PrestaShop\Api;
use Mobipaid\PrestaShop\PaymentRepository;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
 protected const AWAITING = 19;
 protected const PAID = 2;
 protected const CANCELED = 6;
 protected const REFUNDED = 7;
 protected const ERROR = 8;

 /** Requests sent to the Mobipaid API. */
 protected array $apiCalls = [];
 protected FakeRepository $repository;
 protected \Mobipaid $module;

 protected function setUp(): void
 {
  \Shop::reset();
  \Context::fresh();
  \Shop::$config = [
   'MOBIPAID_ACCESS_KEY' => 'mp_test_validkey',
   'MOBIPAID_ENABLE_LOGGING' => '1',
   'MOBIPAID_PAYMENT_STATUS_PENDING' => self::AWAITING,
   'PS_OS_PAYMENT' => self::PAID,
   'PS_OS_CANCELED' => self::CANCELED,
   'PS_OS_REFUND' => self::REFUNDED,
   'PS_OS_ERROR' => self::ERROR,
  ];
  \Shop::$records = [
   'Currency' => [1 => ['iso_code' => 'EUR', 'precision' => 2], 2 => ['iso_code' => 'JPY', 'precision' => 0]],
   'Customer' => [5 => ['email' => 'jane@example.test', 'secure_key' => 'customer-key']],
   'Cart' => [42 => [
    'id_customer' => 5,
    'total' => 23.8,
    'products' => [
     ['name' => 'Mug', 'reference' => 'demo_11', 'cart_quantity' => 2, 'price_wt' => 9.9],
     ['name' => 'Card', 'reference' => '', 'cart_quantity' => 1, 'price_wt' => 4.0],
    ],
   ]],
  ];
  \Shop::$currencies = [['id_currency' => 1]];
  $this->apiCalls = [];
  $this->apiResponds();
  Api::$backoff_us = 0;
  $this->repository = new FakeRepository();
  $this->module = new \Mobipaid();
  (new \ReflectionProperty(\Mobipaid::class, 'repository'))->setValue($this->module, $this->repository);
 }

 protected function tearDown(): void
 {
  Api::$transport = null;
 }

 /** Queue API answers; null means a network error. */
 protected function apiResponds(?array ...$responses): void
 {
  Api::$transport = function (string $url, string $method, array $headers, string $payload) use (&$responses): ?array {
   $this->apiCalls[] = ['url' => $url, 'method' => $method, 'headers' => $headers, 'payload' => $payload];
   $next = array_shift($responses);

   return null === $next ? null : ['status' => $next[0], 'body' => is_string($next[1]) ? $next[1] : json_encode($next[1])];
  };
 }

 /** Start the payment of cart 42 and return its row. */
 protected function startPayment(): array
 {
  $this->apiResponds([200, ['result' => 'success', 'long_url' => 'https://pay.test/x']]);
  $link = $this->module->getProcessor()->start(new \Cart(42), new \Customer(5));
  $this->assertSame(['url' => 'https://pay.test/x', 'error' => ''], $link);

  return $this->repository->rows[42];
 }

 /** Start and pay cart 42. */
 protected function payOrder(): \Order
 {
  $this->startPayment();
  $this->assertSame(200, $this->module->getProcessor()->apply(42, $this->webhookResult()));
  $order = \Shop::$orders[0];
  \Shop::$records['Order'][$order->id] = get_object_vars($order);

  return $order;
 }

 protected function webhookResult(array $changes = []): array
 {
  return $changes + ['status' => 'ACK', 'payment_id' => 'pay-1', 'currency' => 'EUR', 'amount' => '23.80', 'message' => ''];
 }

 protected function paymentStatus(): string
 {
  return $this->repository->rows[42]['status'];
 }

 protected function log(): string
 {
  return implode("\n", array_column(\Shop::$logs, 1));
 }
}
