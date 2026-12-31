<?php

// phpcs:ignoreFile

namespace Mobipaid\PrestaShop\Test\Unit;

use Mobipaid\PrestaShop\Test\TestCase;

final class UpgradeTest extends TestCase
{
 protected function setUp(): void
 {
  parent::setUp();
  $this->module->folder = _PS_ORDER_STATE_IMG_DIR_ . 'module';
 }

 public function test_upgrade_from_1_0_swaps_hooks_and_imports_payments(): void
 {
  \Shop::$config['MOBIPAID_ENABLE_LOGGING'] = 'log_option_yes';

  $this->assertTrue(upgrade_module_1_1_0($this->module));

  $this->assertSame(1, \Shop::$config['MOBIPAID_ENABLE_LOGGING']);
  $this->assertSame(['tables', 'import'], $this->repository->installed);
  $this->assertContains('updateOrderStatus', $this->module->unregistered);
  $this->assertSame(\Mobipaid::HOOKS, $this->module->registered);
 }

 public function test_files_of_1_0_are_removed(): void
 {
  $root = $this->module->folder . '/old';
  foreach (['core', 'views/css'] as $folder) {
   mkdir($root . '/' . $folder, 0700, true);
  }
  touch($root . '/core/mobipaidApi.php');
  touch($root . '/views/css/custom.css');
  $this->module->folder = $root . '/';

  $this->assertTrue(upgrade_module_1_1_0($this->module));

  $this->assertDirectoryDoesNotExist($root . '/core');
  $this->assertFileExists($root . '/views/css/custom.css');
 }
}
