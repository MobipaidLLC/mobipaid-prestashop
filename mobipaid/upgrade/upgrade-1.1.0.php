<?php

/**
 * Copyright © Mobipaid.
 *
 * Licensed under the GNU General Public License v3.0 or later; see LICENSE.
 *
 * @author    Mobipaid <info@mobipaid.com>
 * @copyright Mobipaid
 * @license   https://www.gnu.org/licenses/gpl-3.0.html GPL-3.0-or-later
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Upgrade the module to 1.1.0.
 *
 * Creates the new tables, copies the payments of 1.0.x
 * and removes files that are no longer used.
 *
 * @param Mobipaid $module mobipaid module
 *
 * @return bool true when the upgrade worked
 */
function upgrade_module_1_1_0($module)
{
    $root = rtrim($module->getLocalPath(), '/');
    $obsolete = [
        'controllers/front/paymentReturn.php',
        'core/index.php',
        'core/mobipaidApi.php',
        'views/css/index.php',
        'views/css/payment_options.css',
        'views/img/logo.png',
        'views/templates/front/mobipaid_payment_infos.tpl',
        'views/templates/front/payment_return.tpl',
        'views/templates/hook/displayStatusOrder.tpl',
        'views/templates/hook/infos.tpl',
        'views/templates/hook/payment.tpl',
    ];
    foreach ($obsolete as $file) {
        if (is_file($root . '/' . $file)) {
            unlink($root . '/' . $file);
        }
    }
    foreach (['core', 'views/css'] as $folder) {
        if (is_dir($root . '/' . $folder) && ['.', '..'] === scandir($root . '/' . $folder)) {
            rmdir($root . '/' . $folder);
        }
    }

    $hooks = ['paymentReturn', 'updateOrderStatus', 'displayInvoice', 'displayAdminOrder', 'header', 'actionOrderSlipAdd'];
    foreach ($hooks as $hook) {
        $module->unregisterHook($hook);
    }

    $isLogging = 'log_option_yes' === Configuration::get('MOBIPAID_ENABLE_LOGGING');
    Configuration::updateValue('MOBIPAID_ENABLE_LOGGING', (int) $isLogging);

    return $module->getRepository()->createTables()
        && $module->getRepository()->importLegacyPayments()
        && $module->installOrderState()
        && $module->registerHook(Mobipaid::HOOKS);
}
