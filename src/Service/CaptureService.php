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

use BTiPay\Command\CommandInterface;
use BTiPay\Config\BTiPayConfig;
use BTiPay\Entity\BTIPayPayment;
use BTiPay\Entity\BTIPayRefund;
use BTiPay\Exception\BTRefundException;
use BTiPay\Helper\OrderLock;
use BTiPay\Repository\PaymentRepository;
use BTransilvania\Api\Model\IPayStatuses;
use BTransilvania\Api\Model\Response\DepositResponse;
use BTransilvania\Api\Model\Response\GetOrderStatusResponseModel;
use Psr\Log\LoggerInterface;

if (!defined('_PS_VERSION_')) {
    exit;
}

class CaptureService
{
    protected string $action = 'capture';

    private OrderService $orderService;
    protected BTiPayConfig $btConfig;
    protected PaymentRepository $paymentRepository;
    protected PaymentDetailsService $paymentDetailsService;
    protected CommandInterface $captureCommand;
    protected LoggerInterface $logger;

    public function __construct(
        BTiPayConfig $btConfig,
        PaymentRepository $paymentRepository,
        PaymentDetailsService $paymentDetailsService,
        CommandInterface $captureCommand,
        LoggerInterface $logger,
        OrderService $orderService
    ) {
        $this->btConfig = $btConfig;
        $this->paymentRepository = $paymentRepository;
        $this->paymentDetailsService = $paymentDetailsService;
        $this->captureCommand = $captureCommand;
        $this->logger = $logger;
        $this->orderService = $orderService;
    }

    /**
     * @throws BTRefundException
     * @throws \Exception
     */
    public function execute(array $data, string $type, ?float $amount = null): void
    {
        if (!$this->btConfig->isEnabled()) {
            $this->logger->info('Capture process or BT iPay is disabled.');

            return;
        }

        /** @var \Order $order */
        $order = $data['order'];
        $this->paymentRepository->setPaymentsByOrderId($order->id);
        $pay = $this->paymentRepository->getPayTransaction();
        $loyalty = $this->paymentRepository->getLoyTransaction();
        $paymentDetails = $pay ? $this->paymentDetailsService->get($pay->ipay_id) : null;
        $loyDetails = null;
        $loyId = $paymentDetails ? $paymentDetails->getLoyId() : ($loyalty->ipay_id ?? null);

        if ($loyId) {
            if (!$loyalty || $loyalty->ipay_id !== $loyId) {
                throw new \Exception('Loyalty payment no longer belongs to the order.');
            }
            /** @var GetOrderStatusResponseModel $loyDetails */
            $loyDetails = $this->paymentDetailsService->get($loyId);
        }

        if ($this->reconcileBankAction($order->id, $paymentDetails, $loyDetails)) {
            return;
        }

        $totalApproved = $this->calculateTotalApproved($paymentDetails, $loyDetails);

        if ($amount <= 0 && $this->action !== 'cancel') {
            $this->logger->info($this->action . ' amount is equal with 0' . $pay->currency);
            throw new \Exception($this->action . ' amount is equal with 0' . $pay->currency);
        }

        if (!$amount) {
            $amount = $this->getTotalAmount($order, $type);
        }

        $maxCapture = $this->determineAmount($amount, $totalApproved);

        $captureBoth = false;

        if ($loyDetails && $loyDetails->getAmount() > 0) {
            $loyTotalApproved = $loyDetails->getTotalAvailableForCancel();
            if ($loyDetails->isAuthorized() && $loyTotalApproved > 0) {
                $captureBoth = true;
            }

            if ($captureBoth === true) {
                $loyToCapture = $this->determineAmount($maxCapture, $loyTotalApproved);
                $captureSubject = [
                    'ipayId' => $loyId,
                    'amount' => $loyToCapture,
                    'order_id' => $order->id,
                ];

                $data['loy'] = [
                    'order_id' => $order->id,
                    'ipay_id' => $loyId,
                    'amount' => $loyToCapture,
                    'status' => BTIPayRefund::FAILED,
                    'type' => BTIPayRefund::NONE_REFUND,
                    'is_loy' => 1,
                ];

                /** @var DepositResponse $loyCaptureResponse */
                $loyCaptureResponse = $this->captureCommand->execute($captureSubject);

                if ($loyCaptureResponse->isSuccess()) {
                    $maxCapture -= $loyToCapture;
                    $data['loy']['amount'] = $loyToCapture;
                    $data['loy']['status'] = BTIPayRefund::SUCCESS;
                    if ($loyTotalApproved - $loyToCapture > 0.001) {
                        $data['loy']['type'] = BTIPayRefund::PARTIAL_REFUND;
                    } else {
                        $data['loy']['type'] = BTIPayRefund::FULL_REFUND;
                    }
                }

                $this->recordAction($order->id, $data['loy'], $loyDetails, $paymentDetails && $maxCapture > 0);
            }
        }

        if ($paymentDetails && $maxCapture > 0) {
            $amountApproved = $paymentDetails->getTotalAvailableForCancel();
            $amountApproved = $this->determineAmount($maxCapture, $amountApproved);
            $captureSubject = [
                'ipayId' => $pay->ipay_id,
                'amount' => $amountApproved,
                'order_id' => $order->id,
            ];

            try {
                $paymentCaptureResponse = $this->captureCommand->execute($captureSubject);
            } catch (\Throwable $e) {
                if ($this->action === 'capture' && ($data['loy']['status'] ?? null) === BTIPayRefund::SUCCESS) {
                    $this->orderService->updateOrderStatus($order->id);
                }

                throw $e;
            }

            $data['pay'] = [
                'order_id' => $order->id,
                'ipay_id' => $pay->ipay_id,
                'amount' => $amountApproved,
                'status' => BTIPayRefund::FAILED,
                'type' => BTIPayRefund::NONE_REFUND,
                'is_loy' => 1,
            ];

            if ($paymentCaptureResponse->isSuccess()) {
                $maxCapture -= $amountApproved;
                $data['pay']['amount'] = $amountApproved;
                $data['pay']['status'] = BTIPayRefund::SUCCESS;
                if ($maxCapture > 0.001) {
                    $data['pay']['type'] = BTIPayRefund::PARTIAL_REFUND;
                } else {
                    $data['pay']['type'] = BTIPayRefund::FULL_REFUND;
                }
            }

            $this->recordAction($order->id, $data['pay'], $paymentDetails);
        }
    }

    /** A previous request may have completed at the bank before the local lock timed out. */
    private function reconcileBankAction(
        int $orderId,
        ?GetOrderStatusResponseModel $card,
        ?GetOrderStatusResponseModel $points
    ): bool {
        $status = $this->getSuccessBTStatus();
        $updates = [];
        $transactions = [
            [$this->paymentRepository->getPayTransaction(), $card],
            [$this->paymentRepository->getLoyTransaction(), $points],
        ];
        foreach ($transactions as [$payment, $details]) {
            if (!$payment || !$details) {
                continue;
            }
            $recorded = (float) $this->getActionAmount($payment);
            if ($payment->status === $status && $details->isAuthorized() && $recorded > 0) {
                $updates[] = [$payment->ipay_id, $recorded];
                continue;
            }
            if ($details->getStatus() !== $status) {
                continue;
            }

            $total = $this->action === 'capture' ? $details->getTotalDepositedAmount() : $payment->amount;
            if ($total <= 0) {
                throw new \Exception('Bank status has no matching payment amount.');
            }
            if ($payment->status === $status && $total == $recorded) {
                if ($details === $points && $card && $card->isAuthorized()) {
                    continue;
                }
                // Only a synchronized partial capture can be followed by another deposit.
                if ($this->action === 'capture' && $total < $payment->amount && $details->getTotalAvailableForCancel() > 0) {
                    continue;
                }
            }
            $updates[] = [$payment->ipay_id, $total];
        }

        if (!$updates) {
            return false;
        }
        $this->saveActions($orderId, $updates);

        return true;
    }

    private function recordAction(
        int $orderId,
        array $result,
        GetOrderStatusResponseModel $before,
        bool $cardPending = false
    ): void {
        $total = $result['amount'];
        if ($this->action === 'capture') {
            $total += $before->getTotalDepositedAmount();
        }

        $this->saveActions($orderId, [[$result['ipay_id'], $total]], $result, $cardPending);
    }

    private function saveActions(int $orderId, array $updates, ?array $result = null, bool $cardPending = false): void
    {
        OrderLock::run($orderId, function (\Order $order) use ($updates, $result, $cardPending) {
            $this->paymentRepository->setPaymentsByOrderId($order->id);
            $pay = $this->paymentRepository->getPayTransaction();
            $status = $this->getSuccessBTStatus();
            foreach ($updates as [$id, $total]) {
                $transaction = $id === ($pay->ipay_id ?? null) ? $pay : $this->paymentRepository->getLoyTransaction();
                if (!$transaction || $transaction->ipay_id !== $id) {
                    throw new \Exception('Payment no longer belongs to the order.');
                }

                if ((!$result || $result['status'] === BTIPayRefund::SUCCESS) && $transaction->canTransitionTo($status)) {
                    $this->setActionAmount($transaction, max((float) $this->getActionAmount($transaction), $total));
                    $transaction->status = $status;
                }

                if ($result) {
                    $this->setPaymentData($transaction, $result);
                }
                if (!$this->paymentRepository->save($transaction)) {
                    throw new \Exception('Failed to save payment information.');
                }
            }

            if (!$cardPending && $this->paymentRepository->getOrderPaymentStatus() === $status) {
                $this->completeAction($order);
            }
        });
    }

    protected function setPaymentData(BTIPayPayment $transaction, array $data)
    {
        $paymentData = \json_decode((string) $transaction->data, true) ?? [];
        $paymentData = array_merge($paymentData, [$this->action => $data]);
        $transaction->data = \json_encode($paymentData, true);
    }

    protected function setActionAmount(BTIPayPayment $transaction, $amount)
    {
        $transaction->capture_amount = $amount;
    }

    protected function getActionAmount(?BTIPayPayment $transaction = null)
    {
        if ($transaction) {
            return $transaction->capture_amount;
        }

        return 0;
    }

    private function calculateTotalApproved($paymentDetails, $loyDetails): float
    {
        $totalApproved = 0;
        if ($paymentDetails) {
            $totalApproved = $paymentDetails->getTotalAvailableForCancel();
        }
        if ($loyDetails) {
            $totalApproved += $loyDetails->getTotalAvailableForCancel();
        }

        return $totalApproved;
    }

    /**
     * Get Order Total Amount
     *
     * @param \Order $order
     * @param string $type
     *
     * @return float
     */
    private function getTotalAmount(\Order $order, string $type): float
    {
        $amount = 0;
        if ($type == 'btipay_api_payment_handle') {
            $amount = $order->total_paid;
        }

        return (float) $amount;
    }

    private function determineAmount($amountRequest, float $maxAmountToRefund): float
    {
        if ($amountRequest > $maxAmountToRefund) {
            return $maxAmountToRefund;
        }

        return $amountRequest;
    }

    protected function getSuccessBTStatus()
    {
        return IPayStatuses::STATUS_DEPOSITED;
    }

    protected function getCaptureStatus(string $paymentType, ?string $loyType)
    {
        if (in_array($loyType, [BTIPayRefund::FULL_REFUND, BTIPayRefund::PARTIAL_REFUND])
            && $paymentType == BTIPayRefund::NONE_REFUND) {
            return IPayStatuses::STATUS_DEPOSITED;
        } elseif (in_array($loyType, [BTIPayRefund::FULL_REFUND, BTIPayRefund::PARTIAL_REFUND])
            && $paymentType !== BTIPayRefund::NONE_REFUND) {
            return IPayStatuses::STATUS_APPROVED;
        } elseif ($paymentType == BTIPayRefund::FULL_REFUND || $paymentType == BTIPayRefund::PARTIAL_REFUND) {
            return IPayStatuses::STATUS_DEPOSITED;
        } elseif ($loyType == BTIPayRefund::NONE_REFUND && $paymentType == BTIPayRefund::NONE_REFUND) {
            return false;
        }

        return IPayStatuses::STATUS_APPROVED;
    }

    protected function completeAction(\Order $order): void
    {
        $this->orderService->syncCapture($order);
    }
}
