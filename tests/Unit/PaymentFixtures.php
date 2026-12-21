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

if (!defined('_PS_VERSION_') || PHP_SAPI !== 'cli') {
    exit;
}

define('_DB_NAME_', 'fixture');
define('_DB_PREFIX_', 'ps_');

class Db
{
    public static $payments = [];
    public static $beforeLock;
    public static $timeouts = 0;
    public static $result = 1;
    public static $locked = false;

    public static function getInstance()
    {
        return new self();
    }

    public function escape($value, $htmlOK = false)
    {
        return $value;
    }

    public function getValue($sql, $cache = true)
    {
        if ($sql instanceof DbQuery) {
            return 0;
        }
        if (strpos($sql, 'GET_LOCK') !== false) {
            if (self::$timeouts > 0) {
                --self::$timeouts;

                return 0;
            }
            if (self::$beforeLock) {
                $callback = self::$beforeLock;
                self::$beforeLock = null;
                $callback();
            }
            self::$locked = self::$result == 1;

            return self::$result;
        }
        if (strpos($sql, 'RELEASE_LOCK') !== false) {
            self::$locked = false;

            return 1;
        }

        return Order::$state;
    }

    public function getRow($query, $cache = true)
    {
        return self::$payments[$query->id] ?? false;
    }

    public function executeS($query, $array = true, $cache = true)
    {
        return array_values(self::$payments);
    }
}

class Tools
{
    public static function getValue($name)
    {
        return ['orderId' => 'card', 'token' => 'token', 'secureKey' => 'test'][$name] ?? false;
    }
}

class ModuleFrontController
{
    public $module;
    public $context;
    public $services;
    public $template;
    public $assigned = [];

    public function get($name)
    {
        return $this->services->get($name);
    }

    public function setTemplate($template)
    {
        $this->template = $template;
    }

    public function assign($values)
    {
        $this->assigned = $values;
    }

    public function getModuleLink()
    {
        return 'retry';
    }
}

class PrestaShopLogger
{
    public static function addLog($message, $severity) {}
}

class Cache
{
    public static function clean($key) {}
}

class Order
{
    public static $onStatusUpdate;
    public $id_customer = 1;
    public $id_address_delivery = 1;
    public $id_address_invoice = 2;
    public $id_carrier = 1;
    public $secure_key = 'test';
    public static $state = 14;
    public static $history = [];
    public $total_paid = 100;
    public $id_currency = 1;
    public $reference = 'TEST';
    public $id;
    public $current_state;

    public function __construct($id)
    {
        $this->id = $id;
        $this->current_state = self::$state;
    }

    public function getCurrentState()
    {
        return $this->current_state;
    }

    public function getUniqReference()
    {
        return $this->reference;
    }

    public function hasInvoice()
    {
        return in_array(self::$state, [2, 17, 18], true);
    }

    public function setCurrentState($state)
    {
        if (self::$onStatusUpdate) {
            (self::$onStatusUpdate)(['id_order' => $this->id, 'newOrderStatus' => (object) ['id' => $state]]);
        }
        self::$history[] = self::$state = $this->current_state = $state;
    }

    public static function cleanHistoryCache() {}

    public function getTotalPaid()
    {
        return OrderPayment::$paid;
    }

    public function update()
    {
        return true;
    }
}

class PaymentModule
{
    public $services;

    public function get($name)
    {
        return $this->services->get($name);
    }
}

class Customer
{
    public $email = '';
    public $firstname = '';
    public $lastname = '';
}

class Address
{
    public $id_country = 1;
    public $city;
    public $postcode = '';
    public $phone = '';

    public function __construct($id)
    {
        $this->city = str_repeat('a', $id === 1 ? 39 : 38) . 'ș';
    }
}

class Carrier {}

class Country
{
    public $iso_code = 'RO';
}

class DbQuery
{
    public $id;

    public function select($fields) {}
    public function from($table) {}

    public function where($condition)
    {
        if (preg_match('/ipay_id.*"([^"]+)"/', $condition, $match)) {
            $this->id = $match[1];
        }
    }
}

class ObjectModel
{
    public function save()
    {
        return true;
    }

    public const TYPE_INT = 1, TYPE_STRING = 2, TYPE_FLOAT = 3, TYPE_HTML = 4;

    public function hydrate($data)
    {
        foreach ($data as $field => $value) {
            $this->$field = $value;
        }
    }

    public function update()
    {
        Db::$payments[$this->ipay_id] = get_object_vars($this);

        return true;
    }

    public function add()
    {
        $this->id = count(Db::$payments) + 1;

        return $this->update();
    }
}

class Context
{
    public $shop;

    public static function getContext()
    {
        $context = new self();
        $context->shop = (object) ['id' => 1, 'id_shop_group' => 1];

        return $context;
    }
}

class Configuration
{
    public static $values;

    public static function get($key)
    {
        return self::$values[$key] ?? null;
    }
}

class Validate
{
    public static function isLoadedObject($object)
    {
        return !empty($object->id);
    }
}

class Message
{
    public $message;
    public $id_order;
    public $private;

    public function add() {}
}

class OrderState
{
    public $id;
    public $paid;
    public $deleted = false;

    public function __construct($id)
    {
        $this->id = in_array($id, [2, 17, 18, 43], true) ? $id : null;
        $this->paid = in_array($id, [2, 43], true);
    }
}

class OrderHistory
{
    public static $events = [];
    public $id_order;

    public function changeIdOrderState($target, $order, $reuse)
    {
        $order->setCurrentState($target);
    }

    public function add($autodate = true)
    {
        self::$events[] = ['history', Db::$locked];

        return true;
    }

    public function sendEmail($order, $vars = false)
    {
        self::$events[] = ['email', Db::$locked];

        return true;
    }

    public function addWithemail($autodate, $vars)
    {
        $this->add($autodate);
        $this->sendEmail(new Order($this->id_order), $vars);
    }
}

class OrderPayment
{
    public static $paid;
    public $amount;
    public $id_currency;
    public $date_add;

    public static function getByOrderReference($reference)
    {
        $payment = new self();
        $payment->amount = self::$paid;

        return [$payment];
    }

    public function save()
    {
        self::$paid = $this->amount;

        return true;
    }
}
