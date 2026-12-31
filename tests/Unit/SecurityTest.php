<?php

// phpcs:ignoreFile

namespace Mobipaid\PrestaShop\Test\Unit;

use Mobipaid\PrestaShop\Security;
use Mobipaid\PrestaShop\Test\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class SecurityTest extends TestCase
{
 public function test_webhook_token_is_hmac_sha256_of_order_currency_and_reference(): void
 {
  $token = Security::webhookToken('42', 'usd', 'ps-42', 'secret');

  $this->assertSame(hash_hmac('sha256', '42|USD|ps-42', 'secret'), $token);
  $this->assertTrue(Security::verifyWebhookToken($token, $token));
  $this->assertFalse(Security::verifyWebhookToken(strtoupper($token), $token));
  $this->assertFalse(Security::verifyWebhookToken(null, $token));
  $this->assertFalse(Security::verifyWebhookToken('', ''));
  $this->assertFalse(Security::verifyWebhookToken($token, 'short'));
 }

 public function test_secret_is_32_random_hex_characters(): void
 {
  $secret = Security::generateSecret();

  $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $secret);
  $this->assertNotSame($secret, Security::generateSecret());
 }

 public static function ids(): array
 {
  return [
   'payment id' => ['isValidPaymentId', 'pay_123-A.b', true],
   'payment id int' => ['isValidPaymentId', 123, true],
   'payment id path' => ['isValidPaymentId', '../123', false],
   'payment id sql' => ['isValidPaymentId', "1' OR '1", false],
   'payment id too long' => ['isValidPaymentId', str_repeat('a', 65), false],
   'payment id array' => ['isValidPaymentId', ['1'], false],
   'id' => ['isValidId', '42', true],
   'id int' => ['isValidId', 42, true],
   'id zero' => ['isValidId', '0', false],
   'id leading zero' => ['isValidId', '042', false],
   'id text' => ['isValidId', '42abc', false],
   'id newline' => ['isValidId', "42\n", false],
   'access key' => ['isValidAccessKey', 'mp_live_abcDEF123', true],
   'access key short' => ['isValidAccessKey', 'short', false],
   'access key header injection' => ['isValidAccessKey', "mp_live_abc\r\nX: y", false],
   'access key null' => ['isValidAccessKey', null, false],
   'https url' => ['isHttpsUrl', 'https://pay.mobipaid.io/p/abc', true],
   'http url' => ['isHttpsUrl', 'http://pay.mobipaid.io/p/abc', false],
   'url with user' => ['isHttpsUrl', 'https://user@pay.mobipaid.io/', false],
   'url without host' => ['isHttpsUrl', 'https:///path', false],
   'javascript url' => ['isHttpsUrl', 'javascript:alert(1)', false],
   'url too long' => ['isHttpsUrl', 'https://a.io/' . str_repeat('a', 2048), false],
   'url not string' => ['isHttpsUrl', 1, false],
  ];
 }

 #[DataProvider('ids')]
 public function test_validators(string $method, mixed $value, bool $expected): void
 {
  $this->assertSame($expected, Security::$method($value));
 }

 public function test_amounts_match_at_currency_precision(): void
 {
  $this->assertTrue(Security::amountsMatch('10.30', 10.1 + 0.2));
  $this->assertTrue(Security::amountsMatch(100, '100.4', 0));
  $this->assertFalse(Security::amountsMatch('10.31', '10.30'));
  $this->assertFalse(Security::amountsMatch('', '0'));
  $this->assertFalse(Security::amountsMatch('1', 'abc'));
 }

 public function test_test_keys_start_with_mp_test(): void
 {
  $this->assertTrue(Security::isTestKey('mp_test_abc'));
  $this->assertFalse(Security::isTestKey('mp_live_abc'));
 }

 public function test_plain_text_strips_tags_control_characters_and_length(): void
 {
  $this->assertSame('Declined alert(1) now', Security::plainText("Declined <script>alert(1)</script>\x00\nnow"));
  $this->assertSame(255, mb_strlen(Security::plainText(str_repeat('é', 300))));
  $this->assertSame('', Security::plainText(['x']));
 }

 public function test_redact_masks_sensitive_keys_cards_keys_and_tokens(): void
 {
  $data = [
   'access_key' => 'mp_live_secret',
   'Email' => 'a@b.c',
   'telephone' => '123',
   'payment_address_1' => 'Street 1',
   'nested' => ['firstName' => 'Ann', 'amount' => 10],
   'note' => 'card 4111 1111 1111 1111 key mp_test_abc123 url ?mp_token=abcdef&x=1 Bearer abc.def',
   'json' => '{"secret_key":"s","ok":"yes"}',
   'object' => (object)['token' => 't', 'id' => 1],
   'broken' => '{not json',
   7 => true,
  ];

  $clean = Security::redact($data);

  $this->assertSame('[REDACTED]', $clean['access_key']);
  $this->assertSame('[REDACTED]', $clean['Email']);
  $this->assertSame('[REDACTED]', $clean['telephone']);
  $this->assertSame('[REDACTED]', $clean['payment_address_1']);
  $this->assertSame(['firstName' => '[REDACTED]', 'amount' => 10], $clean['nested']);
  $this->assertSame(
   'card [PAN ****1111] key mp_test_[REDACTED] url ?mp_token=[REDACTED]&x=1 Bearer [REDACTED]',
   $clean['note']
  );
  $this->assertSame(['secret_key' => '[REDACTED]', 'ok' => 'yes'], $clean['json']);
  $this->assertSame(['token' => '[REDACTED]', 'id' => 1], $clean['object']);
  $this->assertSame('{not json', $clean['broken']);
  $this->assertTrue($clean[7]);
 }
}
