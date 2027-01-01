<?php

// phpcs:ignoreFile

namespace Mobipaid\PrestaShop\Test\Unit;

use Mobipaid\PrestaShop\Api;
use Mobipaid\PrestaShop\Test\TestCase;

final class ApiTest extends TestCase
{
 protected function setUp(): void
 {
  parent::setUp();
  Api::configure('mp_live_validkey');
 }

 public function test_configure_picks_the_host_from_the_key(): void
 {
  $this->assertSame('https://live.mobipaid.io/v2', Api::getApiUrl());

  Api::configure(' mp_test_validkey ');
  $this->assertSame('mp_test_validkey', Api::$access_key);
  $this->assertSame('https://test.mobipaid.io/v2', Api::getApiUrl());

  Api::configure(null);
  $this->assertSame('', Api::$access_key);
 }

 public function test_post_is_sent_once_as_json_with_bearer_key(): void
 {
  $this->apiResponds([201, ['result' => 'success', 'long_url' => 'https://pay.test/x']]);

  $response = Api::generatePosLink(['reference' => 'ps-1', 'name' => 'Café/1']);

  $this->assertSame(['response' => ['code' => 201], 'body' => ['result' => 'success', 'long_url' => 'https://pay.test/x']], $response);
  $this->assertCount(1, $this->apiCalls);
  $this->assertSame('https://live.mobipaid.io/v2/pos/generate-link', $this->apiCalls[0]['url']);
  $this->assertSame('POST', $this->apiCalls[0]['method']);
  $this->assertSame('{"reference":"ps-1","name":"Café/1"}', $this->apiCalls[0]['payload']);
  $this->assertContains('Authorization: Bearer mp_live_validkey', $this->apiCalls[0]['headers']);
  $this->assertContains('User-Agent: Mobipaid-PrestaShop/1.1.1', $this->apiCalls[0]['headers']);
 }

 public function test_pos_link_update_is_a_single_put_with_json_body(): void
 {
  $this->apiResponds(null, [200, []]);

  $response = Api::updatePosLink(['currency' => ['ZAR']]);

  $this->assertSame(0, $response['response']['code']);
  $this->assertCount(1, $this->apiCalls);
  $this->assertSame('PUT', $this->apiCalls[0]['method']);
  $this->assertSame('https://live.mobipaid.io/v2/pos', $this->apiCalls[0]['url']);
  $this->assertSame('{"currency":["ZAR"]}', $this->apiCalls[0]['payload']);
 }

 public function test_default_pos_link_uses_given_currencies(): void
 {
  $this->apiResponds([200, []]);

  Api::createDefaultPosLink(['NAD']);

  $this->assertSame(['NAD'], json_decode($this->apiCalls[0]['payload'], true)['currency']);
 }

 public function test_failed_post_is_not_retried(): void
 {
  $this->apiResponds(null, [200, []]);

  $response = Api::doRefund('pay_1', ['amount' => 1.0]);

  $this->assertSame(0, $response['response']['code']);
  $this->assertSame('The Mobipaid API could not be reached.', $response['body']['message']);
  $this->assertCount(1, $this->apiCalls);
  $this->assertSame('https://live.mobipaid.io/v2/refunds/pay_1', $this->apiCalls[0]['url']);
 }

 public function test_get_is_retried_on_network_errors_429_and_5xx(): void
 {
  Api::$backoff_us = 1;
  $this->apiResponds(null, [429, []], [200, 'not json']);

  $response = Api::getPayment('pay_1');

  $this->assertSame(['response' => ['code' => 200], 'body' => []], $response);
  $this->assertCount(3, $this->apiCalls);
  $this->assertSame('', $this->apiCalls[0]['payload']);
 }

 public function test_get_gives_up_after_three_attempts(): void
 {
  $this->apiResponds([500, ['message' => 'down']], [502, []], [503, ['message' => 'still down']], [200, []]);

  $response = Api::getPayment('pay_1');

  $this->assertSame(['response' => ['code' => 503], 'body' => ['message' => 'still down']], $response);
  $this->assertCount(3, $this->apiCalls);
 }

 public function test_invalid_ids_urls_methods_and_keys_never_reach_the_network(): void
 {
  $this->apiResponds([200, []]);

  $this->assertSame('Invalid payment ID.', Api::doRefund('../x', [])['body']['message']);
  $this->assertSame('Invalid payment ID.', Api::getPayment('a b')['body']['message']);
  $refused = 'Refused to call a non-Mobipaid URL or method.';
  $this->assertSame($refused, Api::sendRequest('https://evil.test/v2')['body']['message']);
  $this->assertSame($refused, Api::sendRequest('http://live.mobipaid.io/v2')['body']['message']);
  $this->assertSame($refused, Api::sendRequest('https://live.mobipaid.io:8443/v2')['body']['message']);
  $this->assertSame($refused, Api::sendRequest('https://u@live.mobipaid.io/v2')['body']['message']);
  $this->assertSame($refused, Api::sendRequest('https://live.mobipaid.io/v2', [], 'DELETE')['body']['message']);

  Api::configure('bad key');
  $this->assertSame('Mobipaid access key is missing or invalid.', Api::getPayment('pay_1')['body']['message']);
  $this->assertSame([], $this->apiCalls);
 }

 public function test_allowed_urls(): void
 {
  $this->assertTrue(Api::isAllowedUrl('https://TEST.mobipaid.io/v2/pos'));
  $this->assertFalse(Api::isAllowedUrl('https://live.mobipaid.io.evil.test/'));
  $this->assertFalse(Api::isAllowedUrl('//'));
 }

 public function test_curl_transport_returns_null_on_network_errors(): void
 {
  $this->assertNull(Api::curlTransport('https://127.0.0.1:1/', 'POST', ['Accept: application/json'], '{}'));
  $this->assertNull(Api::curlTransport('http://127.0.0.1:1/', 'GET', [], ''));
 }

 public function test_amounts_are_sent_clean_on_servers_with_serialize_precision_17(): void
 {
  $before = ini_set('serialize_precision', '17');
  Api::configure('mp_test_validkey');
  $this->apiResponds([200, []]);
  Api::sendRequest('https://test.mobipaid.io/v2/refunds/pay-1', ['amount' => 8.9], 'POST');
  $after = ini_set('serialize_precision', (string)$before);

  $this->assertSame('{"amount":8.9}', $this->apiCalls[0]['payload']);
  $this->assertSame('17', $after);
 }
}
