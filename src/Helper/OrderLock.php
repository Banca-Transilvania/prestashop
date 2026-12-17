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

namespace BTiPay\Helper;

use BTiPay\Exception\CouldNotHandleLocking;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Runs an order state change under a MySQL named lock, so the webhook and the customer return
 * cannot change the same order at once.
 */
class OrderLock
{
    private const TIMEOUT_SECONDS = 5;

    /**
     * @param callable $callback receives the order as it is now in the database
     *
     * @return mixed the callback's result
     */
    public static function run(int $orderId, callable $callback)
    {
        $cause = null;
        try {
            $db = \Db::getInstance();
            $name = "'" . pSQL(self::lockName($orderId)) . "'";
            $sql = 'SELECT GET_LOCK(' . $name . ', ' . self::TIMEOUT_SECONDS . ')';
            $result = $db->getValue($sql, false);
            if ($result === 0 || $result === '0') {
                $result = $db->getValue($sql, false);
            }
        } catch (\Throwable $e) {
            $cause = $e;
            $result = false;
        }

        if ((int) $result !== 1) {
            $message = 'BT iPay could not lock order ' . $orderId;
            try {
                \PrestaShopLogger::addLog($message, 3);
            } catch (\Throwable $logError) {
                error_log($message);
            }

            throw new CouldNotHandleLocking('Order update pending. Check the bank status before repeating the operation.', 0, $cause);
        }

        try {
            return $callback(self::loadOrder($orderId));
        } finally {
            $db->getValue('SELECT RELEASE_LOCK(' . $name . ')', false);
        }
    }

    /**
     * Skips PrestaShop's object and query caches, which can hold the state read earlier in the request.
     */
    private static function loadOrder(int $orderId): \Order
    {
        \Cache::clean('objectmodel_Order_' . $orderId . '_*');
        $order = new \Order($orderId);
        $state = \Db::getInstance()->getValue(
            'SELECT `current_state` FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_order` = ' . $orderId,
            false
        );

        if (!\Validate::isLoadedObject($order) || $state === false || $state === null) {
            throw new \Exception('Order not found.');
        }
        $order->current_state = (int) $state;

        return $order;
    }

    private static function lockName(int $orderId): string
    {
        return 'btipay_order_' . md5(_DB_NAME_ . _DB_PREFIX_ . $orderId);
    }
}
