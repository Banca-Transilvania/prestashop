<?php
/**
 * Copyright since 2007 PrestaShop SA and Contributors
 * PrestaShop is an International Registered Trademark & Property of PrestaShop SA
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License version 3.0
 * that is bundled with this package in the file LICENSE.md.
 * It is also available through the world-wide-web at this URL:
 * https://opensource.org/licenses/AFL-3.0
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to license@prestashop.com so we can send you a copy immediately.
 *
 * @author    PrestaShop SA and Contributors <contact@prestashop.com>
 * @copyright Since 2007 PrestaShop SA and Contributors
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License version 3.0
 */
use BTiPay\Config\BTiPayConfig;
use BTiPay\Helper\Encrypt;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Re-saves the stored credentials and saved cards in the current format.
 * Values that cannot be read are left unchanged.
 */
function upgrade_module_1_1_5($module)
{
    $db = Db::getInstance();

    $names = [
        BTiPayConfig::LIVE_USERNAME,
        BTiPayConfig::LIVE_PASSWORD,
        BTiPayConfig::TEST_USERNAME,
        BTiPayConfig::TEST_PASSWORD,
        BTiPayConfig::CALLBACK_KEY,
    ];
    $rows = $db->executeS(
        'SELECT `id_configuration`, `value` FROM `' . _DB_PREFIX_ . 'configuration`
        WHERE `name` IN ("' . implode('", "', $names) . '")'
    );
    foreach ($rows ?: [] as $row) {
        try {
            $value = Encrypt::encryptConfigValue(Encrypt::decryptConfigValue((string) $row['value']));
        } catch (Throwable $e) {
            continue;
        }
        $db->update('configuration', ['value' => pSQL($value)], '`id_configuration` = ' . (int) $row['id_configuration']);
    }

    $cards = $db->executeS('SELECT `id`, `expiration`, `cardholderName`, `pan` FROM `' . _DB_PREFIX_ . 'bt_ipay_cards`');
    foreach ($cards ?: [] as $card) {
        $id = (int) $card['id'];
        unset($card['id']);
        try {
            $card = Encrypt::encryptCard(Encrypt::decryptCard($card));
        } catch (Throwable $e) {
            continue;
        }
        $db->update('bt_ipay_cards', array_map('pSQL', $card), '`id` = ' . $id);
    }

    return true;
}
