<?php
/**
 * Upgrade script for PayFlex 2.1.0
 *
 * Existing installs are kept on the Legacy HTTP URL cron method to avoid
 * breaking their configured cron jobs. New installs default to the Symfony
 * Console Command (PAYFLEX_CRON_MODE = 0).
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_2_1_0($module)
{
    // Preserve legacy behaviour for stores that are upgrading from an older version.
    // They will already have a cron URL configured, so default them to legacy mode.
    if (Configuration::get('PAYFLEX_CRON_MODE') === false) {
        Configuration::updateValue('PAYFLEX_CRON_MODE', 1);
    }

    return true;
}
