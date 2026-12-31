<?php

// phpcs:ignoreFile

namespace Mobipaid\PrestaShop\Test;

use Mobipaid\PrestaShop\PaymentRepository;

/** Payment records kept in memory; PaymentRepositoryTest covers the real SQL. */
final class FakeRepository extends PaymentRepository
{
 public array $rows = [];
 public array $failures = [];
 public array $abandoned = [];
 public array $locks = [];
 public bool $locked = false;
 public bool $canCreate = true;
 public bool $canUpdate = true;
 public array $installed = [];

 public function createTables(): bool
 {
  $this->installed[] = 'tables';
  return true;
 }
 public function importLegacyPayments(): bool
 {
  $this->installed[] = 'import';
  return true;
 }
 public function findByCart(int $cartId): ?array
 {
  return $this->rows[$cartId] ?? null;
 }

 public function findByOrderReference(string $orderReference): ?array
 {
  foreach ($this->rows as $row) {
   if ($row['order_reference'] === $orderReference) {
    return $row;
   }
  }
  return null;
 }

 public function create(int $cartId, array $data): bool
 {
  if ($this->canCreate) {
   $this->rows[$cartId] = $data + ['id_cart' => $cartId, 'status' => self::PENDING, 'order_reference' => '', 'payment_id' => '', 'refunded_amount' => '0.000000', 'message' => '', 'order_mail' => null];
  }
  return $this->canCreate;
 }

 public function update(int $cartId, array $data): void
 {
  if (!$this->canUpdate) {
   throw new \RuntimeException('database is gone');
  }
  $this->rows[$cartId] = array_merge($this->rows[$cartId], $data);
 }

 public function delete(int $cartId): void
 {
  unset($this->rows[$cartId]);
 }
 public function findAbandonedCarts(int $olderThan, int $limit): array
 {
  return $this->abandoned;
 }

 public function withLock(int $cartId, callable $task)
 {
  if ($this->locked) {
   throw new \RuntimeException('another request is still handling this payment');
  }
  $this->locks[] = $cartId;
  return $task();
 }

 public function isRateLimited(string $clientIp, int $maxFailures): bool
 {
  return ($this->failures[$clientIp] ?? 0) >= $maxFailures;
 }
 public function recordFailure(string $clientIp, int $window): void
 {
  $this->failures[$clientIp] = ($this->failures[$clientIp] ?? 0) + 1;
 }
}
