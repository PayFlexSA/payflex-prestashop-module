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
 *  @author    PrestaShop SA <contact@prestashop.com>
 *  @copyright 2007-2018 PrestaShop SA
 *  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
 *  International Registered Trademark & Property of PrestaShop SA
 */

use PrestaShop\PrestaShop\Core\Payment\PaymentOption;
include_once(_PS_MODULE_DIR_.'payflex/PayFlexService.php');
require_once(_PS_MODULE_DIR_.'payflex/src/Updater.php');

if (!defined('_PS_VERSION_')) {
    exit;
}

class Payflex extends PaymentModule
{
    protected $config_form = false;

    public function __construct()
    {
        $this->name = 'payflex';
        $this->tab = 'payments_gateways';
        $this->version = '2.1.1';
        $this->author = 'Payflex';
        $this->need_instance = 1;

        /**
         * Set $this->bootstrap to true if your module is compliant with bootstrap (PrestaShop 1.6)
         */
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->l('Payflex');
        $this->description = $this->l('Payflex - Flex the way you pay.');

        $this->confirmUninstall = $this->l('Are you sure you want to uninstall the Payflex module?');

        // $this->limited_countries = array('UK');
        // $this->limited_currencies = array('NZ');

        $this->ps_versions_compliancy = array('min' => '1.6', 'max' => _PS_VERSION_);
    }

    /**
     * Don't forget to create update methods if needed:
     * http://doc.prestashop.com/display/PS16/Enabling+the+Auto-Update
     */
    /**
     * PS8 + PS9 compatibility: Get order ID from cart ID
     * @param int $cart_id
     * @return int|bool Order ID or false if not found
     */
    public function getOrderIdByCartId($cart_id)
    {
        // PS9 uses getIdByCartId, PS8 uses getOrderByCartId
        if (method_exists('Order', 'getIdByCartId')) {
            // PS9
            return Order::getIdByCartId((int) $cart_id);
        } elseif (method_exists('Order', 'getOrderByCartId')) {
            // PS8
            return Order::getOrderByCartId((int) $cart_id);
        }
        return false;
    }

    /**
     * Get the cron token, generating and storing a random one the first time
     * it is needed (covers both fresh installs and stores upgrading from a
     * version that used the old hard-coded token).
     * @return string
     */
    public function generateCronToken()
    {
        $token = Configuration::get('PAYFLEX_CRON_TOKEN');
        if (empty($token)) {
            $token = bin2hex(random_bytes(20));
            Configuration::updateValue('PAYFLEX_CRON_TOKEN', $token);
        }
        return $token;
    }

    /**
     * Validate a cron token using a constant-time comparison.
     * @param string $token Token to validate
     * @return bool True if token is valid
     */
    public function validateCronToken($token)
    {
        if (empty($token) || !is_string($token)) {
            return false;
        }
        return hash_equals($this->generateCronToken(), $token);
    }

    public function install()
    {
        if (extension_loaded('curl') == false) {
            $this->_errors[] = $this->l('You have to enable the cURL extension on your server to install this module');
            return false;
        }

        $iso_code = Country::getIsoById(Configuration::get('PS_COUNTRY_DEFAULT'));

        // if (in_array($iso_code, $this->limited_countries) == false)
        // {
        //     $this->_errors[] = $this->l('This module is not available in your country');
        //     return false;
        // }

        Configuration::updateValue('PAYFLEX_LIVE_MODE', false);
        Configuration::updateValue('PAYFLEX_CRON_MODE', 0); // 0 = Symfony console (new installs default)
        Configuration::updateValue('PAYFLEX_CRON_TOKEN', bin2hex(random_bytes(20)));

        include dirname(__FILE__) . '/sql/install.php';

        $installed = parent::install() &&
        $this->registerHook('header') &&
        $this->registerHook('displayBackOfficeHeader') &&
        $this->registerHook('payment') &&
        $this->registerHook('paymentOptions') &&
        $this->registerHook('paymentReturn') &&
        $this->registerHook('actionOrderSlipAdd') &&
        $this->registerHook('displayOrderConfirmation') &&
        $this->registerHook('displayOrderDetail') &&
        $this->registerHook('displayPayment') &&
        $this->registerHook('displayProductButtons') &&
        $this->registerHook('displayProductAdditionalInfo');

        // Once this install has succeeded, clean up any earlier copy of the
        // module that a merchant may have left in place (see hasLegacyModule()).
        if ($installed && $this->hasLegacyModule()) {
            $this->removeLegacyModule();
        }

        return $installed;
    }

    /**
     * Name of the earlier, differently-cased copy of this module.
     */
    const LEGACY_MODULE_NAME = 'PayFlex';

    /**
     * Detect whether an earlier copy of this module is still present, either as
     * leftover files on disk or as a separate module record in the database.
     *
     * The comparison is deliberately conservative: it never treats this module's
     * own directory or record as "legacy", so it is safe on both case-sensitive
     * (Linux) and case-insensitive (macOS/Windows) filesystems, where
     * modules/PayFlex and modules/payflex may resolve to the same path.
     *
     * @return bool
     */
    public function hasLegacyModule()
    {
        return $this->getLegacyModuleDir() !== null || $this->getLegacyModuleId() > 0;
    }

    /**
     * Absolute path of a leftover legacy module directory that is genuinely
     * distinct from this module's own directory, or null if none exists.
     *
     * @return string|null
     */
    protected function getLegacyModuleDir()
    {
        $legacyDir = _PS_MODULE_DIR_ . self::LEGACY_MODULE_NAME;
        $legacyMain = $legacyDir . '/' . self::LEGACY_MODULE_NAME . '.php';

        if (!is_dir($legacyDir) || !file_exists($legacyMain)) {
            return null;
        }

        // realpath() collapses case on case-insensitive filesystems, so if the
        // legacy folder resolves to our own directory we must not treat it as
        // legacy (deleting it would delete this module).
        $legacyReal = realpath($legacyDir);
        $selfReal = realpath(_PS_MODULE_DIR_ . $this->name);
        if ($legacyReal !== false && $selfReal !== false && $legacyReal === $selfReal) {
            return null;
        }

        return $legacyDir;
    }

    /**
     * id_module of a separate database record under the legacy name, or 0 if the
     * only match is this module's own record (case-insensitive collation) or none.
     *
     * @return int
     */
    protected function getLegacyModuleId()
    {
        $legacyId = (int) Db::getInstance()->getValue(
            'SELECT id_module FROM `' . _DB_PREFIX_ . 'module`
             WHERE name = \'' . pSQL(self::LEGACY_MODULE_NAME) . '\'
             AND id_module <> ' . (int) $this->id
        );

        return $legacyId > 0 ? $legacyId : 0;
    }

    /**
     * Remove an earlier copy detected by hasLegacyModule(): uninstall a separate
     * database record and delete leftover files on disk. Never touches this
     * module's own record or directory. Failures are logged, not fatal.
     *
     * @return array List of the parts that were removed ('record', 'files').
     */
    public function removeLegacyModule()
    {
        $removed = array();

        $legacyId = $this->getLegacyModuleId();
        if ($legacyId > 0) {
            try {
                $legacy = Module::getInstanceByName(self::LEGACY_MODULE_NAME);
                if ($legacy && (int) $legacy->id === $legacyId && (int) $legacy->id !== (int) $this->id) {
                    $legacy->uninstall();
                } else {
                    // Record lingers but its files are gone: drop it directly.
                    Db::getInstance()->delete('hook_module', 'id_module = ' . (int) $legacyId);
                    Db::getInstance()->delete('module', 'id_module = ' . (int) $legacyId);
                }
                $removed[] = 'record';
            } catch (Throwable $e) {
                PrestaShopLogger::addLog('payflex: could not remove previous module record (' . $e->getMessage() . ')', 2);
            }
        }

        $legacyDir = $this->getLegacyModuleDir();
        if ($legacyDir !== null) {
            try {
                if (Tools::deleteDirectory($legacyDir)) {
                    $removed[] = 'files';
                }
            } catch (Throwable $e) {
                PrestaShopLogger::addLog('payflex: could not remove previous module files (' . $e->getMessage() . ')', 2);
            }
        }

        return $removed;
    }
    /** @var \PayFlex\Updater|null */
    protected $updater;

    /**
     * Lazily build the helper that checks GitHub for newer releases and applies them.
     *
     * @return \PayFlex\Updater
     */
    public function getUpdater()
    {
        if ($this->updater === null) {
            $this->updater = new \PayFlex\Updater($this);
        }

        return $this->updater;
    }

    public function processOrders($id_shop = 0)
    {
        include_once _PS_MODULE_DIR_ . 'payflex/PayFlexService.php';

        if (!$id_shop) {
            $id_shop = (int) Configuration::get('PS_SHOP_DEFAULT');
        }

        $sql = '
        SELECT c.id_cart, c.id_lang, cu.id_customer, c.id_shop, cu.firstname, cu.lastname, cu.email,pf.*, c.secure_key
        FROM ' . _DB_PREFIX_ . 'cart c
        INNER JOIN ' . _DB_PREFIX_ . 'customer cu ON (cu.id_customer = c.id_customer)
        INNER JOIN ' . _DB_PREFIX_ . 'PayFlex pf ON (pf.cart_id = c.id_cart)
        LEFT JOIN ' . _DB_PREFIX_ . 'orders o ON (o.id_cart = c.id_cart)
        WHERE DATE_SUB(CURDATE(),INTERVAL 2 DAY) <= c.date_add AND o.id_order IS NULL
        AND c.id_shop = ' . (int) $id_shop;
        $sql .= Shop::addSqlRestriction(Shop::SHARE_CUSTOMER, 'c');

        $carts = Db::getInstance()->executeS($sql);
        $prod = Configuration::get('PAYFLEX_PRODUCTION', false);
        $clientId = Configuration::get('PAYFLEX_CLIENTID', null);
        $secret = Configuration::get('PAYFLEX_SECRET', null);
        $env = $prod ? 'production' : 'develop';
        $ppService = new PayFlexService($env, $clientId, $secret);
        $module_name = 'payflex';
        $total = 0;

        if (!empty($carts)) {
            foreach ($carts as $cartOrder) {
                $ppOrderId = $cartOrder['partpay_id'];
                $payflexApiResponse = $ppService->getTransactionStatus($ppOrderId);
                if ($payflexApiResponse) {
                    if (isset($payflexApiResponse["orderStatus"]) && $payflexApiResponse["orderStatus"] == "Approved"
                        && $payflexApiResponse["merchantReference"] == $cartOrder['id_cart'])
                    {
                        $cart_id = $cartOrder['id_cart'];
                        $payment_status = Configuration::get('PS_OS_PAYMENT');
                        $message = 'OrderId: ' . $ppOrderId;
                        $secure_key = $cartOrder['secure_key'];
                        $loadCart = new Cart((int) $cart_id);

                        // The cart stays editable until an order exists, so compare against
                        // the amount Payflex actually approved, not the live cart total.
                        $payflexOrderAmount = isset($payflexApiResponse['amount']) ? $payflexApiResponse['amount'] : 0;
                        $cartTotal = (float) $loadCart->getOrderTotal(true, Cart::BOTH);
                        if (abs((float) $payflexOrderAmount - $cartTotal) > 0.01) {
                            PrestaShopLogger::addLog(
                                sprintf('Payflex cron: approved amount for cart %d does not match the current cart total, skipping', (int) $cart_id),
                                3
                            );
                            continue;
                        }

                        // In CLI context there may be no active currency in Context.
                        $currency_id = (int) $loadCart->id_currency;
                        if ($currency_id <= 0) {
                            $currency_id = (int) Configuration::get('PS_CURRENCY_DEFAULT');
                        }

                        // Ensure validateOrder has a complete legacy context when executed from CLI.
                        $context = Context::getContext();
                        $context->cart = $loadCart;
                        $context->customer = new Customer((int) $loadCart->id_customer);
                        $context->currency = new Currency($currency_id);
                        $context->language = new Language((int) $loadCart->id_lang);
                        $context->shop = new Shop((int) $loadCart->id_shop);

                        try {
                            $existingOrderId = (int) $this->getOrderIdByCartId((int) $cart_id);

                            $this->validateOrder(
                                $cart_id,
                                $payment_status,
                                $loadCart->getOrderTotal(),
                                $module_name,
                                $message,
                                array('transaction_id' => $ppOrderId),
                                $currency_id, false,
                                $secure_key
                            );
                            $createdOrderId = (int) $this->getOrderIdByCartId((int) $cart_id);
                            if ($createdOrderId > 0 && $createdOrderId !== $existingOrderId) {
                                $total++;
                            }
                        } catch (Throwable $e) {
                            // Continue processing remaining orders, but keep a debug trace.
                            PrestaShopLogger::addLog(
                                sprintf('Payflex cron: failed to validate cart %d (%s)', (int) $cart_id, $e->getMessage()),
                                3
                            );
                        }
                    }
                }
            }
        }

        return $total;
    }
    public function uninstall()
    {
        Configuration::deleteByName('PAYFLEX_LIVE_MODE');
        Configuration::deleteByName('PAYFLEX_PRODUCTION');
        Configuration::deleteByName('PAYFLEX_WIDGET_ENABLE');
        Configuration::deleteByName('PAYFLEX_CLIENTID');
        Configuration::deleteByName('PAYFLEX_SECRET');
        Configuration::deleteByName('PAYFLEX_CRON_MODE');
        Configuration::deleteByName('PAYFLEX_CRON_TOKEN');
        foreach (\PayFlex\Updater::configurationKeys() as $updateKey) {
            Configuration::deleteByName($updateKey);
        }
        include dirname(__FILE__) . '/sql/uninstall.php';
        return parent::uninstall();
    }
    /**
     * Load the configuration form
     */
    public function getContent()
    {
        /**
         * If values have been submitted in the form, process.
         */
        if (((bool) Tools::isSubmit('submitPayFlexModule')) == true) {
            $this->postProcess();
        }
        if (Tools::isSubmit('submitPayflexRemoveLegacy')) {
            $removed = $this->removeLegacyModule();
            if (!empty($removed)) {
                $this->context->controller->confirmations[] =
                    $this->l('The previous version of the module has been removed.');
            } else {
                $this->context->controller->warnings[] =
                    $this->l('The previous version of the module could not be removed automatically. You may need to delete its folder from your server manually.');
            }
        }
        $updater = $this->getUpdater();

        // Manual "check now" and "update now" actions from the update panel.
        if (Tools::isSubmit('submitPayflexUpdate')) {
            $result = $updater->applyUpdate();
            if ($result['success']) {
                $this->context->controller->confirmations[] = $result['message'];
            } else {
                $this->context->controller->errors[] = $result['message'];
            }
        } elseif (Tools::isSubmit('submitPayflexCheckUpdate')) {
            $updater->getLatestRelease(true);
            $this->context->controller->confirmations[] = $this->l('Checked for updates.');
        }

        $updateAvailable = $updater->isUpdateAvailable();
        $latestRelease = $updater->getCached();

        $token = $this->generateCronToken();

        $store_url = $this->context->link->getBaseLink();
        $cronMode = (int) Configuration::get('PAYFLEX_CRON_MODE');
        $psRootDir = defined('_PS_ROOT_DIR_') ? _PS_ROOT_DIR_ : dirname(dirname(__FILE__) . '/../..');
        $isMultistore = class_exists('Shop') && Shop::isFeatureActive();
        $currentShopId = (int) $this->context->shop->id;
        $baseConsoleCmd = 'php ' . $psRootDir . '/bin/console payflex:process-orders';
        $currentShopConsoleCmd = $baseConsoleCmd . ' --shop-id=' . $currentShopId;
        $legacyCronUrl = $this->context->link->getModuleLink(
            $this->name,
            'cron',
            array(
                'token' => $token,
                'id_shop' => $currentShopId,
            ),
            true
        );

        $this->context->smarty->assign(
            array(
                'module_dir' => $this->_path,
                'payflex_cron' => $legacyCronUrl,
                'payflex_cron_mode' => $cronMode,
                'payflex_console_cmd' => $baseConsoleCmd,
                'payflex_console_cmd_current_shop' => $currentShopConsoleCmd,
                'payflex_console_cmd_effective' => $isMultistore ? $currentShopConsoleCmd : $baseConsoleCmd,
                'payflex_current_shop_id' => $currentShopId,
                'payflex_is_multistore' => (bool) $isMultistore,
                'payflex_has_legacy' => $this->hasLegacyModule(),
                'payflex_legacy_name' => self::LEGACY_MODULE_NAME,
                'payflex_legacy_action' => $this->context->link->getAdminLink('AdminModules', false)
                    . '&configure=' . $this->name
                    . '&tab_module=' . $this->tab
                    . '&module_name=' . $this->name
                    . '&token=' . Tools::getAdminTokenLite('AdminModules'),
                'payflex_current_version' => $this->version,
                'payflex_update_available' => (bool) $updateAvailable,
                'payflex_latest_version' => isset($latestRelease['version']) ? $latestRelease['version'] : '',
                'payflex_latest_notes_url' => isset($latestRelease['notes_url']) ? $latestRelease['notes_url'] : '',
                'payflex_latest_has_package' => !empty($latestRelease['download_url']),
                'payflex_composer_managed' => $updater->isComposerManaged(),
                'payflex_composer_command' => $updater->getComposerCommand(),
                'payflex_update_action' => $this->context->link->getAdminLink('AdminModules', false)
                    . '&configure=' . $this->name
                    . '&tab_module=' . $this->tab
                    . '&module_name=' . $this->name
                    . '&token=' . Tools::getAdminTokenLite('AdminModules'),
        ));
        $output = $this->context->smarty->fetch($this->local_path . 'views/templates/admin/configure.tpl');
        return $output . $this->renderForm();
    }

    /**
     * Create the form that will be displayed in the configuration of your module.
     */
    protected function renderForm()
    {
        $helper = new HelperForm();

        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $helper->module = $this;
        $helper->default_form_language = $this->context->language->id;
        $helper->allow_employee_form_lang = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG', 0);

        $helper->identifier = $this->identifier;
        $helper->submit_action = 'submitPayFlexModule';
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false)
        . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');

        $helper->tpl_vars = array(
            'fields_value' => $this->getConfigFormValues(), /* Add values for your inputs */
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $this->context->language->id,
        );

        return $helper->generateForm(array($this->getConfigForm()));
    }

    /**
     * Create the structure of your form.
     */
    protected function getConfigForm()
    {
        return array(
            'form' => array(
                'legend' => array(
                    'title' => $this->l('Settings'),
                    'icon' => 'icon-cogs',
                ),
                'input' => array(
                    array(
                        'type' => 'switch',
                        'label' => $this->l('Enable'),
                        'name' => 'PAYFLEX_LIVE_MODE',
                        'is_bool' => true,
                        'desc' => $this->l('Use Payflex as a payment option on your site'),
                        'values' => array(
                            array(
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->l('Enabled'),
                            ),
                            array(
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->l('Disabled'),
                            ),
                        ),
                    ),
                    array(
                        'type' => 'switch',
                        'label' => $this->l('Production mode'),
                        'name' => 'PAYFLEX_PRODUCTION',
                        'is_bool' => true,
                        'desc' => $this->l('Use Payflex Production or Sandbox services'),
                        'values' => array(
                            array(
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->l('Production'),
                            ),
                            array(
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->l('Sandbox'),
                            ),
                        ),
                    ),
                    array(
                        'type' => 'switch',
                        'label' => $this->l('Widget Enable'),
                        'name' => 'PAYFLEX_WIDGET_ENABLE',
                        'is_bool' => true,
                        'desc' => $this->l('Use Widget on product page'),
                        'values' => array(
                            array(
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->l('Enabled'),
                            ),
                            array(
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->l('Disabled'),
                            ),
                        ),
                    ),
                    // array(
                    //     'col' => 3,
                    //     'type' => 'text',
                    //     'prefix' => '<i class="icon icon-envelope"></i>',
                    //     'desc' => $this->l('Enter a valid email address'),
                    //     'name' => 'PAYFLEX_ACCOUNT_EMAIL',
                    //     'label' => $this->l('Email'),
                    // ),
                    array(
                        'type' => 'select',
                        'label' => $this->l('Cron Method'),
                        'name' => 'PAYFLEX_CRON_MODE',
                        'desc' => $this->l('Choose how pending Payflex orders are processed. Symfony Console is recommended for PS8/PS9. Legacy HTTP URL is kept for backwards compatibility.'),
                        'options' => array(
                            'query' => array(
                                array('id' => '0', 'name' => $this->l('Symfony Console Command (recommended)')),
                                array('id' => '1', 'name' => $this->l('Legacy HTTP URL')),
                            ),
                            'id' => 'id',
                            'name' => 'name',
                        ),
                    ),
                    array(
                        'type' => 'text',
                        'name' => 'PAYFLEX_CLIENTID',
                        'label' => $this->l('ClientID'),
                        'desc' => $this->l('The ClientID as issued from Payflex'),
                    ),
                    array(
                        'type' => 'text',
                        'name' => 'PAYFLEX_SECRET',
                        'label' => $this->l('Secret'),
                        'desc' => $this->l('The Secret key as issued from Payflex'),
                    )
                ),
                'submit' => array(
                    'title' => $this->l('Save'),
                ),
            ),
        );
    }
    
    /**
     * Set values for the inputs.
     */
    protected function getConfigFormValues()
    {
        return array(
            'PAYFLEX_LIVE_MODE' => Configuration::get('PAYFLEX_LIVE_MODE', true),
            'PAYFLEX_PRODUCTION' => Configuration::get('PAYFLEX_PRODUCTION', false),
            'PAYFLEX_CLIENTID' => Configuration::get('PAYFLEX_CLIENTID', null),
            'PAYFLEX_SECRET' => Configuration::get('PAYFLEX_SECRET', null),
            'PAYFLEX_WIDGET_ENABLE' => Configuration::get('PAYFLEX_WIDGET_ENABLE', null),
            'PAYFLEX_CRON_MODE' => Configuration::get('PAYFLEX_CRON_MODE', 0),
        );
    }

    /**
     * Save form data.
     */
    protected function postProcess()
    {
        $form_values = $this->getConfigFormValues();

        foreach (array_keys($form_values) as $key) {
            Configuration::updateValue($key, Tools::getValue($key));
        }
    }
    
    /**
     * Add the CSS & JavaScript files you want to be loaded in the BO.
     */
    public function hookBackOfficeHeader()
    {
        if (Tools::getValue('module_name') == $this->name) {
            $this->context->controller->addJS($this->_path . 'views/js/back.js');
            $this->context->controller->addCSS($this->_path . 'views/css/back.css');
        }
    }

    /**
     * Add the CSS & JavaScript files you want to be added on the FO.
     */
    public function hookHeader()
    {
        $this->context->controller->addJS($this->_path . '/views/js/front.js');
        $this->context->controller->addCSS($this->_path . '/views/css/front.css');
    }

    public function hookPaymentOptions($params)
    {
        $live = Configuration::get('PAYFLEX_LIVE_MODE', true);
        if ($live != false) {
            // $this->smarty->assign(
            //     $this->getTemplateVars()
            // );
            $newOption = new PaymentOption();
            $newOption->setModuleName($this->name)
                // ->setCallToActionText('Pay with PayFlex')
                ->setLogo(Media::getMediaPath(_PS_MODULE_DIR_ . $this->name . '/checkout.png'))
                ->setAction($this->context->link->getModuleLink($this->name, 'redirect', array(), true));
                // ->setAdditionalInformation($this->fetch('module:payflex/views/templates/front/payment_infos.tpl'));

            return [$newOption];
        }
    }

    /**
     * This method is used to render the payment button,
     * Take care if the button should be displayed or not.
     */
    public function hookPayment($params)
    {
        // $currency_id = $params['cart']->id_currency;
        // $currency = new Currency((int)$currency_id);

        // if (in_array($currency->iso_code, $this->limited_currencies) == false)
        //     return false;

        // $this->smarty->assign('module_dir', $this->_path);

        // return $this->display(__FILE__, 'views/templates/hook/payment.tpl');
        // return 'PayFlex:hookPayment';
    }

    /**
     * This hook is used to display the order confirmation page.
     */
    public function hookPaymentReturn($params)
    {
        // if ($this->active == false)
        //     return;

        // $order = $params['objOrder'];

        // if ($order->getCurrentOrderState()->id != Configuration::get('PS_OS_ERROR'))
        //     $this->smarty->assign('status', 'ok');

        // $this->smarty->assign(array(
        //     'id_order' => $order->id,
        //     'reference' => $order->reference,
        //     'params' => $params,
        //     'total' => Tools::displayPrice($params['total_to_pay'], $params['currencyObj'], false),
        // ));

        // return $this->display(__FILE__, 'views/templates/hook/confirmation.tpl');
        // return 'PayFlex:hookPaymentReturn';
    }

    public function hookActionOrderSlipAdd()
    {
        /* Place your code here. */
        // return 'PayFlex:hookActionOrderSlipAdd';
    }

    public function hookDisplayOrderConfirmation()
    {
        /* Place your code here. */
        // return 'PayFlex:hookDisplayOrderConfirmation';
    }

    public function hookDisplayOrderDetail()
    {
        /* Place your code here. */
        // return 'PayFlex:hookDisplayOrderDetail';
    }

    /* Called when needing to build a list of the available payment solutions,
    during the order process. Ideal location to enable the choice of a payment module
    that you have developed. */
    public function hookDisplayPayment()
    {
        /* Place your code here. */
        // return 'PayFlex:hookDisplayPayment';
    }

    public function hookDisplayProductButtons()
    {
        /* Place your code here. */
        // return 'PayFlex:hookDisplayProductButtons';
    }
   
    public function hookDisplayProductAdditionalInfo($params)
    {
        if (!Configuration::get('PAYFLEX_WIDGET_ENABLE')) {
            return '';
        }

        $clientId = Configuration::get('PAYFLEX_CLIENTID', null);
        $secret = Configuration::get('PAYFLEX_SECRET', null);
        if (empty($clientId) || empty($secret)) {
            return '';
        }

        $prod = Configuration::get('PAYFLEX_PRODUCTION', false);
        $env = $prod ? 'production' : 'develop';
        $ppService = new PayFlexService($env, $clientId, $secret);
        $configuration = $ppService->getMerchantConfiguration();
        if (!$configuration || !isset($configuration->minimumAmount, $configuration->maximumAmount)) {
            return '';
        }

        $minimumAmount = $configuration->minimumAmount;
        $maximumAmount = $configuration->maximumAmount;
        $price = $params['product']['price_amount'];
        return '<script type="text/javascript" src="https://widgets.payflex.co.za/payflex-widget-2.0.1.js?type=calculator&logo_type=purple&pay_type=4&min='.urlencode($minimumAmount).'&max='.urlencode($maximumAmount).'&amount=' . urlencode($price) . '"></script>';
    }
}
