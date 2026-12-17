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

namespace BTiPay\Service;

use BTiPay\Config\BTiPayConfig;
use BTiPay\Entity\BTIPayPayment;
use BTiPay\Helper\OrderLock;
use BTiPay\Repository\PaymentRepository;
use BTransilvania\Api\Model\IPayStatuses;
use Psr\Log\LoggerInterface;

if (!defined('_PS_VERSION_')) {
    exit;
}

class OrderService
{
    private LoggerInterface $logger;
    private PaymentRepository $paymentRepository;
    private BTiPayConfig $config;

    public function __construct(
        PaymentRepository $paymentRepository,
        LoggerInterface $logger,
        BTiPayConfig $config
    ) {
        $this->paymentRepository = $paymentRepository;
        $this->logger = $logger;
        $this->config = $config;
    }

    public function updateOrderStatus($order, ?callable $updatePayment = null)
    {
        $orderId = $order instanceof \Order ? (int) $order->id : (int) $order;

        OrderLock::run($orderId, function (\Order $order) use ($updatePayment) {
            if ($updatePayment) {
                $updatePayment($order);
            }
            $this->applyOrderStatus($order);
        });
    }

    private function applyOrderStatus(\Order $order)
    {
        $this->paymentRepository->setPaymentsByOrderId($order->id);

        $paymentStatus = $this->paymentRepository->getOrderPaymentStatus();
        $orderStatus = $order->current_state;

        if ($paymentStatus === IPayStatuses::STATUS_DEPOSITED) {
            $this->syncCapture($order);

            return;
        }

        $newOrderStatus = $this->mapStatusToOrderState($paymentStatus);

        if ($newOrderStatus != $orderStatus) {
            // The return page may have already set the merchant's own approved state.
            if ($paymentStatus === IPayStatuses::STATUS_APPROVED
                && !$this->config->isAwaitingPaymentState($orderStatus)) {
                return;
            }

            if (!in_array($paymentStatus, BTIPayPayment::PAID_STATUSES, true)
                && !$this->config->isAwaitingPaymentState($orderStatus)) {
                $this->logger->warning('Order state kept: the payment is not accepted and the order no longer awaits payment.', [
                    'order_id' => $order->id,
                    'payment_status' => $paymentStatus,
                ]);

                return;
            }

            $order->setCurrentState($newOrderStatus);
            $order->update();
        }
    }

    public function syncCapture(\Order $order): void
    {
        $totalCaptured = $this->paymentRepository->getCapturedAmount();
        if ($totalCaptured <= 0) {
            return;
        }

        $this->saveCapturedPayment($order, $totalCaptured);
        $captureState = $this->config->getCaptureOrderStatus($totalCaptured, $order->total_paid);
        if ($captureState != $order->current_state && $this->config->canApplyCapture($order->current_state)) {
            $this->setOrderState($order, $captureState, 'Payment captured.');
        }
    }

    public function mapStatusToOrderState($status): int
    {
        $statusMap = [
            IPayStatuses::STATUS_CREATED => (int) \Configuration::get(BTiPayConfig::BTIPAY_STATUS_AWAITING),
            IPayStatuses::STATUS_PENDING => (int) \Configuration::get(BTiPayConfig::BTIPAY_STATUS_AWAITING),
            IPayStatuses::STATUS_DECLINED => (int) \Configuration::get('PS_OS_ERROR'),
            IPayStatuses::STATUS_APPROVED => (int) \Configuration::get(BTiPayConfig::BTIPAY_STATUS_APPROVED),
            IPayStatuses::STATUS_REVERSED => (int) \Configuration::get('PS_OS_CANCELED'),
            IPayStatuses::STATUS_DEPOSITED => (int) \Configuration::get('PS_OS_PAYMENT'),
            IPayStatuses::STATUS_PARTIALLY_REFUNDED => (int) \Configuration::get(BTiPayConfig::BTIPAY_STATUS_PARTIAL_REFUND),
            IPayStatuses::STATUS_REFUNDED => (int) \Configuration::get('PS_OS_REFUND'),
        ];

        return $statusMap[$status] ?? (int) \Configuration::get('PS_OS_ERROR');
    }

    /**
     * Set order state with a message
     *
     * @param \Order $order
     * @param int $stateId
     * @param string $message
     *
     * @throws \PrestaShopException
     */
    public function setOrderState($order, $stateId, $message)
    {
        $history = new \OrderHistory();
        $history->id_order = $order->id;
        $history->changeIdOrderState($stateId, $order, true);
        $history->addWithemail(true, [
            'order_name' => $order->getUniqReference(),
            'message' => $message,
        ]);
    }

    private function saveCapturedPayment(\Order $order, float $total): void
    {
        $payments = \OrderPayment::getByOrderReference($order->reference);
        if ($payments) {
            $payment = array_shift($payments);
            if (round($payment->amount * 100) === round($total * 100)) {
                return;
            }
        } else {
            $payment = new \OrderPayment();
            $payment->order_reference = $order->reference;
            $payment->id_currency = $order->id_currency;
            $payment->payment_method = $order->payment;
            $payment->transaction_id = $this->paymentRepository->getPayTransaction()->ipay_id ?? null;
            $payment->date_add = date('Y-m-d H:i:s');
        }

        $payment->amount = $total;
        if (!$payment->save()) {
            throw new \Exception('Failed to save payment information.');
        }
    }
}
