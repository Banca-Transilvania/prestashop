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

namespace BTiPay\Entity;

use BTransilvania\Api\Model\IPayStatuses;

if (!defined('_PS_VERSION_')) {
    exit;
}

class BTIPayPayment extends \ObjectModel
{
    public const PAID_STATUSES = ['APPROVED', 'DEPOSITED', 'REVERSED', 'PARTIALLY_REFUNDED', 'REFUNDED'];

    public $id;
    public $order_id;
    public $ipay_id;
    public $parent_ipay_id;
    public $ipay_url;
    public $payment_tries;
    public $amount;
    public $capture_amount;
    public $refund_amount;
    public $cancel_amount;
    public $status;
    public $currency;
    public $data;
    public $updated_at;
    public $created_at;

    public static $definition = [
        'table' => 'bt_ipay_payments',
        'primary' => 'id',
        'fields' => [
            'order_id' => ['type' => self::TYPE_INT, 'validate' => 'isUnsignedId'],
            'ipay_id' => ['type' => self::TYPE_STRING, 'validate' => 'isGenericName'],
            'parent_ipay_id' => ['type' => self::TYPE_STRING, 'validate' => 'isGenericName'],
            'ipay_url' => ['type' => self::TYPE_STRING, 'validate' => 'isUrl'],
            'payment_tries' => ['type' => self::TYPE_INT, 'validate' => 'isInt'],
            'amount' => ['type' => self::TYPE_FLOAT, 'validate' => 'isPrice'],
            'capture_amount' => ['type' => self::TYPE_FLOAT, 'validate' => 'isPrice'],
            'refund_amount' => ['type' => self::TYPE_FLOAT, 'validate' => 'isPrice'],
            'cancel_amount' => ['type' => self::TYPE_FLOAT, 'validate' => 'isPrice'],
            'status' => ['type' => self::TYPE_STRING, 'validate' => 'isGenericName'],
            'currency' => ['type' => self::TYPE_STRING, 'validate' => 'isString'],
            'data' => ['type' => self::TYPE_HTML, 'validate' => 'isCleanHtml'],
        ],
    ];

    public function canTransitionTo(string $status, ?float $captured = null): bool
    {
        if ($captured !== null && round($captured * 100) < round((float) $this->capture_amount * 100)) {
            return false;
        }
        if ($this->status === $status) {
            return true;
        }

        switch ($this->status) {
            case IPayStatuses::STATUS_APPROVED:
                return in_array($status, self::PAID_STATUSES, true);
            case IPayStatuses::STATUS_DEPOSITED:
                return in_array($status, [IPayStatuses::STATUS_PARTIALLY_REFUNDED, IPayStatuses::STATUS_REFUNDED], true);
            case IPayStatuses::STATUS_PARTIALLY_REFUNDED:
                return $status === IPayStatuses::STATUS_REFUNDED;
            case IPayStatuses::STATUS_REVERSED:
            case IPayStatuses::STATUS_REFUNDED:
                return false;
            default:
                return true;
        }
    }
}
