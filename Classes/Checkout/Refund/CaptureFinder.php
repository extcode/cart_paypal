<?php

declare(strict_types=1);

namespace Extcode\CartPaypal\Checkout\Refund;

/*
 * This file is part of the package extcode/cart-paypal.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

use Extcode\Cart\Domain\Model\Order\Item;
use Extcode\Cart\Domain\Model\Order\Payment;
use Extcode\Cart\Domain\Repository\Order\PaymentRepository;
use Extcode\CartPaypal\Checkout\Payment\PaymentProvider;
use Extcode\CartPaypal\Checkout\Payment\TransactionStatus;

/**
 * The id of the capture is stored as note of the paid transaction, see
 * TransactionWriter::changeStatus().
 */
final class CaptureFinder
{
    public function __construct(
        private readonly PaymentRepository $paymentRepository,
    ) {}

    /**
     * The capture of an order paid with PayPal, empty if it is not paid yet.
     */
    public function findCaptureId(Item $orderItem): string
    {
        $payment = $orderItem->getPayment();
        if (!$payment instanceof Payment || PaymentProvider::tryFrom($payment->getProvider()) === null) {
            return '';
        }

        foreach ($payment->getTransactions() as $transaction) {
            if ($transaction->getStatus() === TransactionStatus::Paid->value && $transaction->getNote() !== '') {
                return $transaction->getNote();
            }
        }

        return '';
    }

    public function findOrderItemByCaptureId(string $captureId): ?Item
    {
        if ($captureId === '') {
            return null;
        }

        $query = $this->paymentRepository->createQuery();
        $query->getQuerySettings()->setRespectStoragePage(false);
        $query->matching(
            $query->logicalAnd(
                $query->in('provider', PaymentProvider::values()),
                $query->equals('transactions.status', TransactionStatus::Paid->value),
                $query->equals('transactions.note', $captureId)
            )
        );

        $payment = $query->execute()->getFirst();
        $orderItem = $payment instanceof Payment ? $payment->getItem() : null;

        return $orderItem instanceof Item ? $orderItem : null;
    }
}
