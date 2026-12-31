<?php

// phpcs:ignoreFile

namespace Mobipaid\PrestaShop\Test\Unit;

use Mobipaid\PrestaShop\AccessKeyCheck;
use Mobipaid\PrestaShop\Test\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class AccessKeyCheckTest extends TestCase
{
 private const POS = ['currency' => ['EUR'], 'fixed_price' => ['currency' => ['EUR']]];

 public static function answers(): array
 {
  $custom = self::POS + ['additional_info' => [['name' => 'x']]];
  $added = 'Mobipaid could not add USD to your POS link: Not allowed';
  $manual = 'Your Mobipaid POS link does not accept USD.';

  return [
   'accepted' => [[[200, self::POS]], ['EUR'], '', 1],
   'currency added' => [[[200, self::POS], [200, []]], ['EUR', 'USD'], '', 2],
   'currency refused' => [[[200, self::POS], [400, ['message' => 'Not allowed']]], ['EUR', 'USD'], $added, 2],
   'currency refused without reason' => [[[200, self::POS], [400, []]], ['EUR', 'USD'], $manual, 2],
   'custom fields are left alone' => [[[200, $custom]], ['EUR', 'USD'], $manual, 1],
   'no pos link yet' => [[[404, []], [200, []]], ['EUR'], '', 2],
   'pos link not created' => [[[404, []], [400, ['message' => 'Not allowed']]], [], 'rejected the access key: Not allowed', 2],
   'key refused' => [[[401, ['message' => 'Unauthorized']]], ['EUR'], 'rejected the access key: Unauthorized', 1],
   'key refused without reason' => [[[403, []]], ['EUR'], 'could not be checked', 1],
  ];
 }

 #[DataProvider('answers')]
 public function test_key_and_pos_link_are_checked(array $responses, array $currencies, string $error, int $calls): void
 {
  $this->apiResponds(...$responses);

  $result = (new AccessKeyCheck($this->module))->run('mp_test_validkey', $currencies);

  '' === $error ? $this->assertSame('', $result) : $this->assertStringContainsString($error, $result);
  $this->assertCount($calls, $this->apiCalls);
 }

 public function test_malformed_key_is_not_sent(): void
 {
  $this->assertStringContainsString('not a valid', (new AccessKeyCheck($this->module))->run('nope', ['EUR']));
  $this->assertSame([], $this->apiCalls);
 }
}
