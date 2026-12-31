<?php

/**
 * PHPUnit bootstrap.
 *
 * Defines the PrestaShop constants the module reads, loads Composer's autoloader
 * (test classes are PSR-4 mapped in composer.json), the PrestaShop doubles and the module.
 */

// phpcs:ignoreFile

define('MOBIPAID_MODULE', dirname(__DIR__) . '/mobipaid');
define('_PS_VERSION_', '9.2.2');
define('_DB_PREFIX_', 'ps_');
define('_DB_NAME_', 'shop');
define('_MYSQL_ENGINE_', 'InnoDB');
define('_PS_MAIL_DIR_', '/mails/');
define('_PS_ORDER_STATE_IMG_DIR_', sys_get_temp_dir() . '/mobipaid-prestashop-tests-' . getmypid() . '/');

if (!is_dir(_PS_ORDER_STATE_IMG_DIR_)) {
 mkdir(_PS_ORDER_STATE_IMG_DIR_, 0700, true);
}

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/stubs/prestashop.php';
require_once MOBIPAID_MODULE . '/mobipaid.php';
foreach (['payment', 'paymentResponse', 'validation'] as $controller) {
 require_once MOBIPAID_MODULE . '/controllers/front/' . $controller . '.php';
}
require_once MOBIPAID_MODULE . '/upgrade/upgrade-1.1.0.php';
