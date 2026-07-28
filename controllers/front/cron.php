<?php
/**
 * 2007-2018 PrestaShop
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/afl-3.0.php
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
 * @copyright 2007-2018 PrestaShop SA
 * @license   http://opensource.org/licenses/afl-3.0.php Academic Free License (AFL 3.0)
 * International Registered Trademark & Property of PrestaShop SA
 */

class PayflexCronModuleFrontController extends ModuleFrontController
{
    public $auth = false;
    public $guestAllowed = true;

    public function initContent()
    {
        parent::initContent();
        header('Content-Type: text/plain; charset=utf-8');

        if (!$this->module || !$this->module->active || !Module::isInstalled($this->module->name)) {
            die('Module is not active or not installed.');
        }

        if (!$this->module->validateCronToken(Tools::getValue('token'))) {
            die('Bad token');
        }

        if ((int) Configuration::get('PAYFLEX_CRON_MODE') === 0) {
            die('This store is configured to use the Symfony Console Command (payflex:process-orders). Change the Cron Method setting to "Legacy HTTP URL" to use this endpoint.');
        }

        $shops = Db::getInstance()->executeS('SELECT id_shop FROM `' . _DB_PREFIX_ . 'shop`');
        $shopIds = array();
        foreach ($shops as $shop) {
            $shopIds[] = (int) $shop['id_shop'];
        }

        $requestedShopId = (int) Tools::getValue('id_shop');
        $idShop = in_array($requestedShopId, $shopIds, true)
            ? $requestedShopId
            : (int) Configuration::get('PS_SHOP_DEFAULT');

        $this->module->cron = true;
        $total = (int) $this->module->processOrders($idShop);

        if ($total > 0) {
            die('Total: ' . $total . ' order(s) fetched from Payflex');
        }

        die('No Data to Fetch');
    }
}
