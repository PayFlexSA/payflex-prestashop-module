<?php
/**
 * 2007-2020 PrestaShop SA and Contributors
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License 3.0 (AFL-3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * https://opensource.org/licenses/AFL-3.0
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to license@prestashop.com so we can send you a copy immediately.
 *
 * DISCLAIMER
 *
 * Do not edit or add to this file if you wish to upgrade PrestaShop to newer
 * versions in the future. If you wish to customize PrestaShop for your
 * needs please refer to http://www.prestashop.com for more information.
 *
 * @author    PrestaShop SA <contact@prestashop.com>
 * @copyright 2007-2020 PrestaShop SA and Contributors
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 * International Registered Trademark & Property of PrestaShop SA
 */

/*
 * This file can be called using a cron to get data from payflex automatically.
 * This is the legacy HTTP-based method. For PS8/PS9 the Symfony Console Command
 * (payflex:process-orders) is preferred and can be selected in the module settings.
 */
include dirname(__FILE__) . '/../../config/config.inc.php';
include_once _PS_MODULE_DIR_ . 'PayFlex/PayFlexService.php';

/* Check security token */
if (!Tools::isPHPCLI()) {
    include dirname(__FILE__) . '/../../init.php';

    $payflex = Module::getInstanceByName('PayFlex');
    if (!$payflex->validateCronToken(Tools::getValue('token')) || !Module::isInstalled('PayFlex')) {
        die('Bad token');
    }
}
$module_name = 'PayFlex';
$payflex = Module::getInstanceByName($module_name);

/* Check if the module is enabled */
if ($payflex->active) {
    /* Refuse to run if the console-command cron mode is selected */
    if ((int) Configuration::get('PAYFLEX_CRON_MODE') === 0) {
        die('This store is configured to use the Symfony Console Command (payflex:process-orders). Change the Cron Method setting to "Legacy HTTP URL" to use this endpoint.');
    }

    /* Check if the requested shop exists */
    $shops = Db::getInstance()->ExecuteS('SELECT id_shop FROM `' . _DB_PREFIX_ . 'shop`');
    $list_id_shop = array();
    foreach ($shops as $shop) {
        $list_id_shop[] = (int) $shop['id_shop'];
    }
    $id_shop = (Tools::getIsset('id_shop') && in_array(Tools::getValue('id_shop'), $list_id_shop)) ? (int) Tools::getValue('id_shop') : (int) Configuration::get('PS_SHOP_DEFAULT');
    $payflex->cron = true;

    $total = $payflex->processOrders($id_shop);

    if ($total > 0) {
        die('Total: ' . $total . ' order(s) fetched from PayFlex');
    } else {
        die('No Data to Fetch');
    }
}
