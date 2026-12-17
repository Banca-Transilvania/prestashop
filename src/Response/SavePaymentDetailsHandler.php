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

namespace BTiPay\Response;

use BTiPay\Entity\BTIPayPayment;
use BTiPay\Exception\CommandException;
use BTiPay\Helper\OrderLock;
use BTiPay\Helper\SubjectReader;
use BTiPay\Repository\PaymentRepository;
use BTiPay\Service\PaymentDetailsService;
use BTransilvania\Api\Model\IPayStatuses;
use BTransilvania\Api\Model\Response\GetOrderStatusResponseModel;
use BTransilvania\Api\Model\Response\ResponseModelInterface;

if (!defined('_PS_VERSION_')) {
    exit;
}

class SavePaymentDetailsHandler implements HandlerInterface
{
    private PaymentRepository $paymentRepository;
    private PaymentDetailsService $paymentDetailsService;
    private HandlerInterface $orderHandlers;

    public function __construct(
        PaymentRepository $paymentRepository,
        PaymentDetailsService $paymentDetailsService,
        HandlerInterface $orderHandlers
    ) {
        $this->paymentRepository = $paymentRepository;
        $this->paymentDetailsService = $paymentDetailsService;
        $this->orderHandlers = $orderHandlers;
    }

    /**
     * Handles the saving of transaction data from a payment gateway response.
     *
     * @param array $handlingSubject subject containing the order information
     * @param GetOrderStatusResponseModel $response response from the payment gateway
     *
     * @return void
     *
     * @throws CommandException
     */
    public function handle(array $handlingSubject, ResponseModelInterface $response): void
    {
        $iPayId = SubjectReader::readIPayId($handlingSubject);
        $payment = $this->paymentRepository->findByIPayId($iPayId);

        if (!$payment || !$payment->order_id) {
            throw new CommandException('Payment or Order not found.');
        }

        $loyId = $response->getLoyId();
        $loyDetails = $loyId ? $this->paymentDetailsService->get($loyId) : null;

        OrderLock::run((int) $payment->order_id, function (\Order $order) use (
            $handlingSubject, $response, $iPayId, $loyId, $loyDetails
        ) {
            $payment = $this->paymentRepository->findByIPayId($iPayId);
            if (!$payment || (int) $payment->order_id !== (int) $order->id) {
                throw new CommandException('Payment or Order not found.');
            }

            if (!$payment->canTransitionTo($response->getStatus(), $response->getTotalDepositedAmount())) {
                return;
            }

            $this->paymentRepository->setPaymentsByOrderId($order->id);
            $loyTransaction = null;
            if ($loyId) {
                $loyTransaction = $this->paymentRepository->prepareLoyaltyPayment($payment, $loyId, $loyDetails);
                $stored = $this->paymentRepository->getLoyTransaction();
                $alreadyCaptured = $stored && $stored->ipay_id === $loyId && $stored->status === IPayStatuses::STATUS_DEPOSITED;
                if (!$loyTransaction && !$alreadyCaptured) {
                    return;
                }
            }

            $this->paymentRepository->updatePaymentFromResponse($payment, $response, $iPayId, $iPayId);
            if (!$this->paymentRepository->save($payment)) {
                throw new CommandException('Payment Transaction can not be saved in database');
            }
            if ($loyTransaction && !$this->paymentRepository->save($loyTransaction)) {
                throw new CommandException('Loyalty Transaction can not be saved in database');
            }

            $this->paymentRepository->setPayTransaction($payment);
            if ($loyTransaction) {
                $this->paymentRepository->setLoyTransaction($loyTransaction);
            }

            $handlingSubject['order'] = $order;
            $handlingSubject['payment'] = $payment;
            $handlingSubject['amountPaid'] = $this->paymentRepository->getCapturedAmount();
            if (!$this->paymentRepository->getLoyTransaction()) {
                $handlingSubject['amountPaid'] += $response->getLoyAmount();
            }
            if ($response->getStatus() === IPayStatuses::STATUS_APPROVED
                && $this->paymentRepository->getOrderPaymentStatus() === IPayStatuses::STATUS_DEPOSITED) {
                $handlingSubject['paymentStatus'] = IPayStatuses::STATUS_DEPOSITED;
            }
            $this->orderHandlers->handle($handlingSubject, $response);
        });
    }
}
