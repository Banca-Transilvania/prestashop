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

        $payStatus = $this->paymentRepository->getPayTransaction()->status ?? null;
        $loyStatus = $this->paymentRepository->getLoyTransaction()->status ?? null;

        $paymentStatus = IPayStatuses::getCombinedStatus($payStatus, $loyStatus);
        $orderStatus = $order->current_state;

        if ($paymentStatus === IPayStatuses::STATUS_DEPOSITED) {
            $loyCaptured = $this->paymentRepository->getLoyTransaction()->capture_amount ?? 0;
            $paymentCaptured = $this->paymentRepository->getPayTransaction()->capture_amount ?? 0;
            $totalCaptured = $loyCaptured + $paymentCaptured;
            $captureState = $this->config->getCaptureOrderStatus($totalCaptured, $order->total_paid);
            if ($captureState != $orderStatus) {
                $this->createInvoiceAndMarkAsPaid($order, $totalCaptured, $captureState);
            }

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

    /**
     * @param \Order $order
     * @param float $totalAmountCaptured
     *
     * @return bool
     *
     * @throws \Exception
     */
    protected function createInvoiceAndMarkAsPaid($order, $totalAmountCaptured, $newOrderStatus)
    {
        try {
            if (!\Validate::isLoadedObject($order)) {
                throw new \Exception('Order not found.');
            }

            /** @var \OrderPayment $orderPayments */
            $orderPayments = \OrderPayment::getByOrderReference($order->reference);
            if (count($orderPayments) > 0) {
                $orderPayment = array_shift($orderPayments);
            } else {
                // No OrderPayment yet (customer never returned; webhook is the
                // sole finalizer). Create it instead of failing.
                $orderPayment = new \OrderPayment();
                $orderPayment->order_reference = $order->reference;
                $orderPayment->id_currency = $order->id_currency;
                $orderPayment->payment_method = $order->payment;
                $orderPayment->transaction_id = $this->paymentRepository->getPayTransaction()->ipay_id ?? null;
                $orderPayment->date_add = date('Y-m-d H:i:s');
            }

            $orderPayment->amount = $totalAmountCaptured;

            if (!$orderPayment->save()) {
                throw new \Exception('Failed to save payment information.');
            }

            $this->logger->info('Order and payment marked as paid.');

            if ($order && !$order->hasInvoice()) {
                $this->setOrderState($order, $newOrderStatus, 'Invoice generated programmatically.');

                if ($order->hasInvoice()) {
                    return true;
                } else {
                    throw new \Exception('Invoice creation failed.');
                }
            }
        } catch (\Exception $e) {
            $this->logger->error('Failed to mark order as paid: ' . $e->getMessage());
            throw new \Exception('Error processing order payment status.');
        }

        return false;
    }
}
