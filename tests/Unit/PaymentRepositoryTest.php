<?php

// phpcs:ignoreFile

namespace Mobipaid\PrestaShop\Test\Unit;

use Mobipaid\PrestaShop\PaymentRepository;
use Mobipaid\PrestaShop\Test\TestCase;

final class PaymentRepositoryTest extends TestCase
{
 private PaymentRepository $db;

 protected function setUp(): void
 {
  parent::setUp();
  $this->db = new PaymentRepository();
 }

 private function sql(): string
 {
  return implode("\n", \Shop::$sql);
 }

 public function test_tables_are_created_with_a_unique_cart(): void
 {
  $this->assertTrue($this->db->createTables());
  $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS `ps_mobipaid_payment`', $this->sql());
  $this->assertStringContainsString('UNIQUE KEY `id_cart`', $this->sql());
  $this->assertStringContainsString('`ps_mobipaid_rate_limit`', $this->sql());

  \Shop::$dbResults = [false];
  $this->assertFalse($this->db->createTables());
 }

 public function test_legacy_payments_are_copied_only_when_the_old_table_exists(): void
 {
  $this->assertTrue($this->db->importLegacyPayments());
  $this->assertCount(1, \Shop::$sql);

  \Shop::$dbResults = [[['x']], true];
  $this->assertTrue($this->db->importLegacyPayments());
  $this->assertStringContainsString('INSERT IGNORE INTO `ps_mobipaid_payment`', $this->sql());
  $this->assertStringContainsString("r.`payment_id` <> ''", $this->sql());
 }

 public function test_rows_are_found_by_cart_and_escaped_reference(): void
 {
  \Shop::$dbResults = [['id_cart' => 42], false];
  $this->assertSame(['id_cart' => 42], $this->db->findByCart(42));
  $this->assertNull($this->db->findByOrderReference("A' OR 1=1"));
  $this->assertStringContainsString("`order_reference` = 'A\\' OR 1=1'", $this->sql());

  \Shop::$sql = [];
  $this->assertNull($this->db->findByOrderReference(''));
  $this->assertSame([], \Shop::$sql);
 }

 public function test_create_replaces_the_row_and_update_escapes_values(): void
 {
  $this->assertTrue($this->db->create(42, ['reference' => 'ps-42', 'secret_key' => 's', 'currency' => 'EUR', 'amount' => 23.8]));
  $this->db->update(42, ['message' => "it's", 'order_mail' => null]);
  $this->db->delete(42);

  $this->assertStringStartsWith('REPLACE mobipaid_payment', \Shop::$sql[0]);
  $this->assertStringContainsString("it\\\\'s", \Shop::$sql[1]);
  $this->assertStringContainsString('"order_mail":{"type":"sql","value":"NULL"}', \Shop::$sql[1]);
  $this->assertSame('DELETE mobipaid_payment WHERE `id_cart` = 42', \Shop::$sql[2]);

  \Shop::$dbResults = [false];
  $this->expectException(\RuntimeException::class);
  $this->db->update(42, ['status' => 'success']);
 }

 public function test_abandoned_carts_are_limited(): void
 {
  \Shop::$dbResults = [[['id_cart' => '7'], ['id_cart' => '8']], false];

  $this->assertSame([7, 8], $this->db->findAbandonedCarts(60, 5));
  $this->assertSame([], $this->db->findAbandonedCarts(60, 5));
  $this->assertStringEndsWith('LIMIT 5', \Shop::$sql[0]);
 }

 public function test_lock_is_released_after_the_task_even_when_it_fails(): void
 {
  \Shop::$dbResults = ['1'];
  try {
   $this->db->withLock(42, static function (): void {
    throw new \LogicException('task failed');
   });
   $this->fail('The exception should reach the caller.');
  } catch (\LogicException $e) {
   $this->assertSame("SELECT RELEASE_LOCK('shop.mobipaid.42')", end(\Shop::$sql));
  }

  \Shop::$dbResults = ['0'];
  $this->expectException(\RuntimeException::class);
  $this->db->withLock(42, static fn() => null);
 }

 public function test_failed_attempts_are_counted_per_hashed_ip(): void
 {
  \Shop::$dbResults = ['20', '19'];
  $this->assertTrue($this->db->isRateLimited('203.0.113.7', 20));
  $this->assertFalse($this->db->isRateLimited('203.0.113.7', 20));

  $this->db->recordFailure('203.0.113.7', 900);
  $this->assertStringContainsString(hash('sha256', '203.0.113.7'), $this->sql());
  $this->assertStringNotContainsString('203.0.113.7', $this->sql());
  $this->assertStringContainsString('ON DUPLICATE KEY UPDATE', $this->sql());
 }
}
