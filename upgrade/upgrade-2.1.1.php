<?php
/**
 * Upgrade script for PayFlex 2.1.1
 *
 * - Adds the `consumed` flag to the PayFlex table so an approved Payflex
 *   orderId can only ever be used to validate one PrestaShop order.
 * - Replaces the hard-coded cron token with a random one stored in
 *   Configuration.
 * - Unregisters the hooks the module no longer implements.
 * - Removes the on-disk token cache, which is now held in Configuration.
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_2_1_1($module)
{
    $table = _DB_PREFIX_ . 'PayFlex';

    $column = Db::getInstance()->getRow(
        'SELECT COLUMN_NAME FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'' . pSQL($table) . '\' AND COLUMN_NAME = \'consumed\''
    );

    if (empty($column)) {
        Db::getInstance()->execute(
            'ALTER TABLE `' . $table . '` ADD `consumed` tinyint(1) NOT NULL DEFAULT 0'
        );
    }

    if (empty(Configuration::get('PAYFLEX_CRON_TOKEN'))) {
        Configuration::updateValue('PAYFLEX_CRON_TOKEN', bin2hex(random_bytes(20)));
    }

    $unusedHooks = array(
        'payment',
        'paymentReturn',
        'actionOrderSlipAdd',
        'displayOrderConfirmation',
        'displayOrderDetail',
        'displayPayment',
        'displayProductButtons',
    );
    foreach ($unusedHooks as $hookName) {
        $module->unregisterHook($hookName);
    }

    $staleTokenCache = _PS_MODULE_DIR_ . 'payflex/cache.txt';
    if (file_exists($staleTokenCache)) {
        @unlink($staleTokenCache);
    }

    return true;
}
