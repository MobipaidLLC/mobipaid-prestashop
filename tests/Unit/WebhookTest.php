<?php

// phpcs:ignoreFile

namespace Mobipaid\PrestaShop\Test\Unit;

use Mobipaid\PrestaShop\Security;
use Mobipaid\PrestaShop\Test\TestCase;
use Mobipaid\PrestaShop\Webhook;
use PHPUnit\Framework\Attributes\DataProvider;

final class WebhookTest extends TestCase
{
 private const IP = '203.0.113.7';

 private function query(string $subject = '42'): array
 {
  $row = $this->startPayment();

  return ['id_cart' => '42', 'mp_token' => Security::webhookToken($subject, 'EUR', 'ps-42', $row['secret_key'])];
 }

 private static function payload(): array
 {
  return ['status' => 'ack', 'payment_id' => 'pay-1', 'currency' => 'eur', 'amount' => 23.8];
 }

 public static function bodies(): array
 {
  $json = json_encode(self::payload());
  $nested = json_encode(['result' => 'ACK', 'response' => ['id' => 'pay-1', 'currency' => 'EUR', 'amount' => '23.80']]);

  return [
   'form field' => [['response' => $json], ''],
   'json with a string' => [[], json_encode(['response' => $json])],
   'json with an object' => [[], json_encode(['response' => self::payload()])],
   'plain result' => [[], $json],
   'nested in a form field' => [['response' => $nested], ''],
   'nested with a status' => [[], str_replace('result', 'status', $nested)],
  ];
 }

 #[DataProvider('bodies')]
 public function test_every_payload_shape_pays_the_order(array $post, string $body): void
 {
  $this->assertSame(200, $this->module->getWebhook()->handle($this->query(), $post, $body, self::IP));
  $this->assertSame('success', $this->paymentStatus());
 }

 public function test_forged_requests_are_refused_and_rate_limited(): void
 {
  $valid = $this->query();
  $webhook = $this->module->getWebhook();
  $post = ['response' => json_encode(self::payload())];
  $forged = [
   [],
   ['id_cart' => '42'],
   ['id_cart' => '42', 'mp_token' => str_repeat('a', 64)],
   ['id_cart' => '42', 'mp_token' => [$valid['mp_token']]],
   ['id_cart' => ['42'], 'mp_token' => $valid['mp_token']],
   ['id_cart' => '99', 'mp_token' => $valid['mp_token']],
  ];
  foreach ($forged as $query) {
   $this->assertSame(403, $webhook->handle($query, $post, '', self::IP));
  }
  $this->assertSame(6, $this->repository->failures[self::IP]);

  $this->repository->failures[self::IP] = Webhook::MAX_FAILURES;
  $this->assertSame(429, $webhook->handle($valid, $post, '', self::IP));
  $this->assertSame('pending', $this->paymentStatus());
 }

 public function test_return_link_token_cannot_confirm_a_payment(): void
 {
  $this->assertSame(403, $this->module->getWebhook()->handle($this->query('return-42'), ['response' => json_encode(self::payload())], '', self::IP));
 }

 public function test_payments_of_1_0_have_no_secret_and_are_refused(): void
 {
  $this->query();
  $this->repository->rows[42]['secret_key'] = '';
  $token = Security::webhookToken('42', 'EUR', 'ps-42', '');

  $this->assertSame(403, $this->module->getWebhook()->handle(['id_cart' => '42', 'mp_token' => $token], [], '{}', self::IP));
 }

 public function test_bad_bodies_are_refused(): void
 {
  $query = $this->query();
  $webhook = $this->module->getWebhook();

  $this->assertSame(413, $webhook->handle($query, [], str_repeat('x', Webhook::MAX_BODY_BYTES + 1), self::IP));
  $this->assertSame(400, $webhook->handle($query, [], '', self::IP));
  $this->assertSame(400, $webhook->handle($query, ['response' => 'not json'], '', self::IP));
  $this->assertSame(422, $webhook->handle($query, ['response' => '{"status":["ACK"],"amount":{}}'], '', self::IP));
 }
}
