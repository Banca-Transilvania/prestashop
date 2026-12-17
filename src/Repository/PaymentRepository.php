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

namespace BTiPay\Repository;

use BTiPay\Entity\BTIPayPayment;
use BTransilvania\Api\Model\IPayStatuses;
use BTransilvania\Api\Model\Response\ResponseModelInterface;

if (!defined('_PS_VERSION_')) {
    exit;
}

class PaymentRepository
{
    private ?BTIPayPayment $payTransaction = null;
    private ?BTIPayPayment $loyTransaction = null;

    /**
     * Finds all payments by order ID.
     *
     * @param int $orderId the ID of the order
     *
     * @return BTIPayPayment[] returns an array of payment objects or an empty array if none found
     */
    public function findByOrderId($orderId): array
    {
        $sql = new \DbQuery();
        $sql->select('*');
        $sql->from(BTIPayPayment::$definition['table']);
        $sql->where('`order_id` = ' . (int) $orderId);

        try {
            $results = \Db::getInstance()->executeS($sql, true, false);
            $payments = [];

            foreach ($results as $result) {
                $payment = new BTIPayPayment();
                $payment->hydrate($result);

                if (isset($result['updated_at'])) {
                    $payment->updated_at = $result['updated_at'];
                }

                $payments[] = $payment;
            }

            return $payments;
        } catch (\PrestaShopException $e) {
            // Log error
            return [];
        }
    }

    public function getCombinedStatus(array $payments)
    {
        $payStatus = null;
        $loyStatus = null;
        /** @var BTIPayPayment $payment */
        foreach ($payments as $payment) {
            if ($payment->currency === 'LOY') {
                $loyStatus = $payment->status;
            } else {
                $payStatus = $payment->status;
            }
        }

        return IPayStatuses::getCombinedStatus($payStatus, $loyStatus);
    }

    /**
     * Computes the combined (card + loyalty) status from raw payment rows.
     *
     * Returns null when the order has no loyalty (currency='LOY') row, so the
     * combined status is only surfaced for split card/points payments.
     *
     * @param array $rows rows as returned by findPaymentsByOrderIdAsArray()
     *
     * @return string|null
     */
    public function getCombinedStatusFromRows(array $rows): ?string
    {
        $payStatus = null;
        $loyStatus = null;
        $hasLoy = false;
        foreach ($rows as $row) {
            if (($row['currency'] ?? null) === 'LOY') {
                $loyStatus = $row['status'] ?? null;
                $hasLoy = true;
            } else {
                $payStatus = $row['status'] ?? null;
            }
        }

        if (!$hasLoy) {
            return null;
        }

        return IPayStatuses::getCombinedStatus($payStatus, $loyStatus);
    }

    /**
     * Finds all payments by order ID and returns them as an array of arrays.
     *
     * @param int $orderId the ID of the order
     *
     * @return array returns an array of associative arrays containing payment data
     */
    public function findPaymentsByOrderIdAsArray(int $orderId): array
    {
        $sql = new \DbQuery();
        $sql->select('*');
        $sql->from(BTIPayPayment::$definition['table']);
        $sql->where('`order_id` = ' . (int) $orderId);

        try {
            $results = \Db::getInstance()->executeS($sql);
            if (!$results) {
                return [];
            }

            return $results;
        } catch (\PrestaShopException $e) {
            return [];
        }
    }

    public function getOrderByIPayId(string $iPayId): ?\Order
    {
        try {
            $payment = $this->findByIPayId($iPayId);
            if ($payment && $payment->order_id) {
                return new \Order($payment->order_id);
            }
        } catch (\Exception $exception) {
        }

        return null;
    }

    public function getOrderByPayment(BTIPayPayment $payment): ?\Order
    {
        try {
            if ($payment->order_id) {
                return new \Order($payment->order_id);
            }
        } catch (\Exception $exception) {
        }

        return null;
    }

    /**
     * Get the sum of all payments approved amounts with status 'success' by order ID.
     *
     * @param int $orderId
     *
     * @return float
     */
    public function getTotalApprovedAmountByOrderId(int $orderId): float
    {
        $sql = new \DbQuery();
        $sql->select('SUM(amount) as total_approved');
        $sql->from('bt_ipay_payments');
        $sql->where('order_id = ' . (int) $orderId);
        $sql->where('status = "' . IPayStatuses::STATUS_APPROVED . '"');

        $result = \Db::getInstance()->getValue($sql);

        if (!$result) {
            return 0.0;
        }

        return (float) $result;
    }

    /**
     * Get the sum of all payments capture amounts with status 'success' by order ID.
     *
     * @param int $orderId
     *
     * @return float
     */
    public function getTotalCaptureAmountByOrderId(int $orderId): float
    {
        $sql = new \DbQuery();
        $sql->select('SUM(capture_amount) as total_captured');
        $sql->from('bt_ipay_payments');
        $sql->where('order_id = ' . (int) $orderId);
        $statuses = [
            IPayStatuses::STATUS_DEPOSITED,
            IPayStatuses::STATUS_PARTIALLY_REFUNDED,
            IPayStatuses::STATUS_REFUNDED,
        ];
        $statusString = implode('", "', $statuses);
        $sql->where('status IN ("' . $statusString . '")');

        $result = \Db::getInstance()->getValue($sql);

        if (!$result) {
            return 0.0;
        }

        return (float) $result;
    }

    /**
     * Finds a payment by IPay ID.
     *
     * @param string $iPayId the ID of the order
     *
     * @return BTIPayPayment|null returns the payment object or null if not found
     */
    public function findByIPayId(string $iPayId): ?BTIPayPayment
    {
        $escapedIPayId = pSQL($iPayId);

        $sql = new \DbQuery();
        $sql->select('*');
        $sql->from(BTIPayPayment::$definition['table']);
        $sql->where('`ipay_id` = "' . $escapedIPayId . '"');

        try {
            $result = \Db::getInstance()->getRow($sql, false);
            if (!$result) {
                return null;
            }

            $payment = new BTIPayPayment();
            $payment->hydrate($result);

            return $payment;
        } catch (\PrestaShopException $e) {
            // Log error
            return null;
        }
    }

    public function save(BTIPayPayment $payment): bool
    {
        try {
            if ($payment->id) {
                return $payment->update();
            } else {
                return $payment->add();
            }
        } catch (\PrestaShopException $e) {
            // Handle or log the error
            return false;
        }
    }

    /**
     * @throws \PrestaShopDatabaseException
     * @throws \PrestaShopException
     */
    public function updateData(BTIPayPayment $payment)
    {
        $payment->update();
    }

    /**
     * Updates a payment object with details from a response model.
     *
     * @param BTIPayPayment $payment the payment object to update
     * @param ResponseModelInterface $response the response model with payment details
     */
    public function updatePaymentFromResponse(
        BTIPayPayment $payment,
        ResponseModelInterface $response,
        $ipayId,
        $parentId
    ): void {
        $payment->ipay_id = $ipayId;
        $payment->parent_ipay_id = $parentId;
        $payment->status = $response->getStatus();
        $payment->amount = $response->getAmount();
        $payment->currency = $response->getCurrencyCode();
        $payment->capture_amount = $response->getTotalDepositedAmount();
    }

    /** Returns null if the loyalty response would overwrite a newer payment or another order. */
    public function prepareLoyaltyPayment(
        BTIPayPayment $parent,
        string $loyId,
        ResponseModelInterface $details
    ): ?BTIPayPayment {
        $payment = $this->findByIPayId($loyId);
        if (!$payment) {
            $payment = new BTIPayPayment();
            $payment->order_id = $parent->order_id;
            $payment->payment_tries = 0;
        } elseif ((int) $payment->order_id !== (int) $parent->order_id
            || !$payment->canTransitionTo($details->getStatus(), $details->getTotalDepositedAmount())) {
            return null;
        }

        $this->updatePaymentFromResponse($payment, $details, $loyId, $parent->ipay_id);

        return $payment;
    }

    public function setPayments(array $payments)
    {
        $this->payTransaction = null;
        $this->loyTransaction = null;
        foreach ($payments as $payment) {
            if ($payment->currency !== 'LOY') {
                $this->payTransaction = $payment;
                break;
            }
        }

        foreach ($payments as $payment) {
            if ($payment->currency !== 'LOY') {
                continue;
            }

            // A retry can leave a loyalty row linked to an earlier card transaction.
            if (!$this->payTransaction || !$payment->parent_ipay_id || $payment->parent_ipay_id === $this->payTransaction->ipay_id) {
                $this->loyTransaction = $payment;
                break;
            }
        }
    }

    public function setPaymentsByOrderId($orderId)
    {
        $this->setPayments($this->findByOrderId($orderId));
    }

    public function getCapturedAmount(): float
    {
        return ($this->payTransaction->capture_amount ?? 0) + ($this->loyTransaction->capture_amount ?? 0);
    }

    public function getOrderPaymentStatus(): ?string
    {
        $card = $this->payTransaction->status ?? null;
        $loyalty = $this->loyTransaction->status ?? null;
        $status = IPayStatuses::getCombinedStatus($card, $loyalty);
        if ($status === IPayStatuses::STATUS_APPROVED
            && in_array(IPayStatuses::STATUS_DEPOSITED, [$card, $loyalty], true)
            && $this->getCapturedAmount() > 0) {
            return IPayStatuses::STATUS_DEPOSITED;
        }

        return $status;
    }

    public function getPayTransaction(): ?BTIPayPayment
    {
        return $this->payTransaction;
    }

    public function setPayTransaction(?BTIPayPayment $payTransaction): void
    {
        $this->payTransaction = $payTransaction;
    }

    public function getLoyTransaction(): ?BTIPayPayment
    {
        return $this->loyTransaction;
    }

    public function setLoyTransaction(?BTIPayPayment $loyTransaction): void
    {
        $this->loyTransaction = $loyTransaction;
    }
}
