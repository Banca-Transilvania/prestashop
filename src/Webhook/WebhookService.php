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

namespace BTiPay\Webhook;

use BTiPay\Entity\BTIPayPayment;
use BTiPay\Entity\BTIPayRefund;
use BTiPay\Repository\PaymentRepository;
use BTiPay\Repository\RefundRepository;
use BTiPay\Service\OrderService;
use BTiPay\Service\PaymentDetailsService;
use BTransilvania\Api\Model\IPayStatuses;

if (!defined('_PS_VERSION_')) {
    exit;
}

class WebhookService
{
    private const ORDER_STATUS_ACCEPTED = 2;
    private const ORDER_STATUS_CANCELED = 6;
    private const ORDER_STATUS_REFUNDED = 7;
    private const ORDER_STATUS_ERROR = 8;

    private BTPayJwt $jwtDecoder;
    private \Monolog\Logger $logger;
    private \BTiPay\Config\BTiPayConfig $config;
    private PaymentRepository $paymentRepository;
    private RefundRepository $refundRepository;
    private PaymentDetailsService $paymentDetailsService;
    private OrderService $orderService;

    private \stdClass $payload;

    public function __construct(
        BTPayJwt $jwtDecoder,
        \Monolog\Logger $logger,
        \BTiPay\Config\BTiPayConfig $config,
        PaymentRepository $paymentRepository,
        RefundRepository $refundRepository,
        PaymentDetailsService $paymentDetailsService,
        OrderService $orderService
    ) {
        $this->jwtDecoder = $jwtDecoder;
        $this->logger = $logger;
        $this->config = $config;
        $this->paymentRepository = $paymentRepository;
        $this->refundRepository = $refundRepository;
        $this->paymentDetailsService = $paymentDetailsService;
        $this->orderService = $orderService;
    }

    public function executeWebhook(\stdClass $payload)
    {
        $this->payload = $payload;

        $paymentEngineId = $this->getPaymentEngineId();
        if ($paymentEngineId === null) {
            throw new \Exception('Cannot find payment id');
        }

        $paymentStatus = $this->getPaymentStatus();
        if ($paymentStatus === null) {
            throw new \Exception('Cannot find payment status');
        }

        /** @var BTIPayPayment $paymentData */
        $paymentData = $this->getPaymentData();

        if ($paymentData === null) {
            throw new \Exception('Cannot not find payment data in the database');
        }

        $orderId = $this->getOrderId($paymentData);
        if ($orderId === null) {
            throw new \Exception('Cannot find order');
        }

        $details = null;
        $loyDetails = null;
        if (!$this->hasFailed() && $paymentData->canTransitionTo($paymentStatus)) {
            if (in_array($paymentStatus, [IPayStatuses::STATUS_APPROVED, IPayStatuses::STATUS_DEPOSITED], true)) {
                try {
                    $details = $this->paymentDetailsService->get($paymentEngineId);
                    $loyId = $details->getLoyId();
                    if ($loyId && $loyId !== $paymentEngineId && $paymentData->currency !== 'LOY') {
                        $loyDetails = $this->paymentDetailsService->get($loyId);
                    }
                } catch (\Throwable $e) {
                    if ($paymentStatus === IPayStatuses::STATUS_DEPOSITED) {
                        throw $e;
                    }
                    $this->logger->error('Failed to enrich approved payment', [
                        'ipay_id' => $paymentEngineId,
                        'Exception message' => $e->getMessage(),
                    ]);
                }
            } elseif (in_array($paymentStatus, [IPayStatuses::STATUS_REFUNDED, IPayStatuses::STATUS_PARTIALLY_REFUNDED], true)) {
                $details = $this->paymentDetailsService->get($paymentEngineId);
            }
        }

        $this->orderService->updateOrderStatus($orderId, function (\Order $order) use ($paymentStatus, $details, $loyDetails) {
            $payment = $this->getPaymentData();
            if (!$payment || (int) $payment->order_id !== (int) $order->id) {
                throw new \Exception('Payment or order not found.');
            }
            if (!$payment->canTransitionTo($paymentStatus)) {
                return;
            }
            if ($paymentStatus === IPayStatuses::STATUS_DECLINED) {
                $this->decline($payment);

                return;
            }
            if ($this->hasFailed()) {
                return;
            }

            switch ($paymentStatus) {
                case IPayStatuses::STATUS_APPROVED:
                    $this->approve($payment, $details);
                    break;
                case IPayStatuses::STATUS_DEPOSITED:
                    $this->capture($payment, $details);
                    break;
                case IPayStatuses::STATUS_REVERSED:
                    $this->reverse($payment);
                    break;
                case IPayStatuses::STATUS_REFUNDED:
                case IPayStatuses::STATUS_PARTIALLY_REFUNDED:
                    $this->refund($payment, $order, $details);
                    break;
            }

            if ($loyDetails) {
                $loyalty = $this->paymentRepository->prepareLoyaltyPayment($payment, $details->getLoyId(), $loyDetails);
                if ($loyalty && !$this->paymentRepository->save($loyalty)) {
                    throw new \Exception('Failed to save loyalty payment.');
                }
            }
        });

        return true;
    }

    private function approve(BTIPayPayment $paymentData, $details)
    {
        $paymentData->status = IPayStatuses::STATUS_APPROVED;
        if ($details && $details->getAmount() > 0) {
            $paymentData->amount = $details->getAmount();
            $paymentData->currency = $details->getCurrencyCode();
        }
        $this->paymentRepository->save($paymentData);
    }

    private function decline(BTIPayPayment $paymentData)
    {
        if (!in_array($paymentData->status, [IPayStatuses::STATUS_PENDING, IPayStatuses::STATUS_CREATED], true)) {
            return;
        }
        $paymentData->status = IPayStatuses::STATUS_DECLINED;
        $this->paymentRepository->save($paymentData);
    }

    private function capture(BTIPayPayment $paymentData, $paymentDetails)
    {
        $totalCaptured = $paymentDetails->getTotalDepositedAmount();

        if ($totalCaptured <= 0 || !$paymentData->canTransitionTo(IPayStatuses::STATUS_DEPOSITED, $totalCaptured)) {
            return;
        }

        $paymentData->status = IPayStatuses::STATUS_DEPOSITED;
        $paymentData->capture_amount = $totalCaptured;
        if (!$this->paymentRepository->save($paymentData)) {
            throw new \Exception('Failed to save captured payment.');
        }
    }

    private function reverse(BTIPayPayment $paymentData)
    {
        $totalCaptured = $paymentData->amount;

        if ($totalCaptured > 0) {
            $paymentData->status = IPayStatuses::STATUS_REVERSED;
            $paymentData->cancel_amount = $totalCaptured;
        }

        $this->paymentRepository->save($paymentData);
    }

    private function refund(BTIPayPayment $paymentData, \Order $order, $paymentDetails)
    {
        $totalRefunded = $paymentDetails->getTotalRefunded();
        $status = $paymentDetails->getStatus();

        if ($totalRefunded > 0 && $totalRefunded >= (float) $paymentData->refund_amount
            && $paymentData->canTransitionTo($status)) {
            $paymentData->status = $status;
            $paymentData->refund_amount = $totalRefunded;

            $alreadyRefundedAmount = $this->refundRepository->getTotalRefundedAmountByIpayId($paymentData->ipay_id);
            $refundAmount = $totalRefunded - $alreadyRefundedAmount;

            if ($refundAmount > 0.001) {
                $paymentiPayRefund = new BTIPayRefund();
                $paymentiPayRefund->order_id = $order->id;
                $paymentiPayRefund->return_id = time();
                $paymentiPayRefund->ipay_id = $paymentData->ipay_id;
                $paymentiPayRefund->amount = $refundAmount;
                $paymentiPayRefund->status = BTIPayRefund::SUCCESS;
                if ($status == IPayStatuses::STATUS_PARTIALLY_REFUNDED) {
                    $paymentiPayRefund->type = BTIPayRefund::PARTIAL_REFUND;
                } else {
                    $paymentiPayRefund->type = BTIPayRefund::FULL_REFUND;
                }
                $paymentiPayRefund->currency = $paymentData->currency;

                $paymentiPayRefund->save();
            }
        }

        $this->paymentRepository->save($paymentData);
    }

    private function addRefund(string $paymentId, \Order $orderService): bool
    {
        $paymentDetails = $this->paymentDetailsService->get($paymentId);

        $paymentTotalRefund = $paymentDetails->getTotalRefunded();
        $availableAmount = $paymentDetails->getTotalAvailableForRefund();

        $refundAmount = $paymentTotalRefund - $this->getRefundedAmount($orderService);
        if ($refundAmount > 0) {
            $data['order'] = $orderService;
            $this->refundService->execute($data, 'webhook', $refundAmount);
            $orderStatus = $this->orderService->mapStatusToOrderState(IPayStatuses::STATUS_REFUNDED);
            $message = sprintf('Successfully refunded amount %s', $refundAmount);
            $this->setOrderState($orderService, $orderStatus, $message);
        }

        return abs($availableAmount) - $refundAmount < 0.001;
    }

    private function getPaymentEngineId(): ?string
    {
        if (property_exists($this->payload, 'mdOrder')
            && is_string($this->payload->mdOrder)
        ) {
            return $this->payload->mdOrder;
        }

        return null;
    }

    private function hasFailed(): bool
    {
        return property_exists($this->payload, 'status') && is_scalar($this->payload->status) && (int) $this->payload->status !== 1;
    }

    private function getPaymentStatus(): ?string
    {
        if (property_exists($this->payload, 'operation') && is_string($this->payload->operation)) {
            return strtoupper($this->payload->operation);
        }

        return null;
    }

    private function getOrderId(BTIPayPayment $paymentData): ?int
    {
        if (property_exists($paymentData, 'order_id')
            && is_scalar($paymentData->order_id)
        ) {
            return (int) $paymentData->order_id;
        }

        return null;
    }

    private function getPaymentData(): ?BTIPayPayment
    {
        return $this->paymentRepository->findByIPayId($this->getPaymentEngineId());
    }

    /**
     * Get the total amount refunded for a given order.
     *
     * @param \Order $order the ID of the order
     *
     * @return float the total amount refunded
     */
    public function getRefundedAmount(\Order $order): float
    {
        if (!\Validate::isLoadedObject($order)) {
            throw new \Exception('Invalid Order ID');
        }

        $totalRefunded = 0.0;

        // Loop through each order detail to calculate the total refunded amount
        foreach ($order->getOrderDetailList() as $orderDetailData) {
            $orderDetail = new \OrderDetail($orderDetailData['id_order_detail']);

            // Calculate the refunded amount for this order detail
            $quantityRefunded = $orderDetail->product_quantity_refunded;
            $amountRefunded = $orderDetail->total_refunded_tax_incl;

            $totalRefunded += $quantityRefunded * $orderDetail->unit_price_tax_incl;
            $totalRefunded += $amountRefunded;
        }

        return $totalRefunded;
    }

    /**
     * Set order state with a message
     *
     * @param \Order $order
     * @param int $stateId
     * @param string $message
     *
     * @throws PrestaShopException
     */
    private function setOrderState($order, $stateId, $message)
    {
        $history = new \OrderHistory();
        $history->id_order = $order->id;
        $history->changeIdOrderState($stateId, $order, true);
        $history->addWithemail(true, [
            'order_name' => $order->getUniqReference(),
            'message' => $message,
        ]);
    }
}
