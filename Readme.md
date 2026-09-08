# Payflex Gateway for PrestaShop

A payment gateway integration for PrestaShop that enables Payflex payment processing.

## Features
- Buy now, pay later checkout through Payflex
- Product page instalment calculator widget
- Automatic recovery of approved payments where the shopper did not return to the store

## Requirements
- PrestaShop 8.x or 9.x
- PHP 7.4 or later, with the cURL extension enabled
- A store currency of ZAR

## Installation

### From a release ZIP
1. Download the latest `payflex-<version>.zip` from the [releases page](https://github.com/PayFlexSA/payflex-prestashop-module/releases)
2. In the back office go to **Modules > Module Manager > Upload a module** and upload the ZIP
3. Configure your Payflex credentials

### With Composer
```bash
composer require payflex/prestashop-gateway
```
The shop's root `composer.json` must allow the installer plugin:
```json
{ "config": { "allow-plugins": { "composer/installers": true } } }
```

> **Upgrading from 2.0.x:** the module folder was renamed from `PayFlex` to `payflex`.
> Record your ClientID and Secret, uninstall the old module, then install this one.

## Configuration
Open **Modules > Module Manager > Payflex > Configure** and set your ClientID and Secret.
Payflex is only offered at checkout once the credentials are saved and the cart is priced
in ZAR.

## CRON Setup
Pending orders are reconciled by a scheduled task. Pick a method under **Cron Method** on
the configure page.

**Symfony console (recommended for PrestaShop 8 and 9):**
```bash
*/5 * * * * php /path/to/shop/bin/console payflex:process-orders
```
On a multistore install, pass the shop: `--shop-id=1`

**Legacy HTTP URL:** kept for backwards compatibility. The URL includes a token unique to
your install and is shown on the configure page.

## Support
For support, please email [integrations@payflex.co.za](mailto:integrations@payflex.co.za)
