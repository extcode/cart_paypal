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
use Extcode\Cart\Domain\Order\Fulfillment\Refund\ProviderRefundResult;
use Extcode\Cart\Domain\Order\Fulfillment\Refund\Refund;
use Extcode\Cart\Domain\Order\Fulfillment\Refund\RefundExecutionOutcome;
use Extcode\Cart\Domain\Order\History\OrderChange;
use Extcode\Cart\Domain\Order\History\OrderChangeRepository;
use Extcode\Cart\Domain\Order\History\OrderChangeType;
use Extcode\CartPaypal\Api\ApiException;
use Extcode\CartPaypal\Api\PayPalClient;
use Extcode\CartPaypal\Checkout\Payment\OrderRequestBuilder;
use Psr\Log\LoggerInterface;

/**
 * Pays back a refund of cart via the capture of the order.
 */
final class CaptureRefunder
{
    /**
     * The identifier of PayPal in the CollectRefundProvidersEvent of cart.
     */
    public const REFUND_PROVIDER = 'paypal';

    private const NOTE_TO_PAYER_MAX_LENGTH = 255;

    /**
     * The reason of a refund which may have reached PayPal, e.g. after a
     * timeout. Executing it again sends the same request, PayPal answers with
     * the result of the first one.
     */
    public const REASON_UNCERTAIN = 'PayPal did not answer, execute the refund again to get its result';

    public function __construct(
        private readonly CaptureFinder $captureFinder,
        private readonly PayPalClient $client,
        private readonly OrderChangeRepository $orderChangeRepository,
        private readonly LoggerInterface $logger,
    ) {}

    public function canRefund(Item $orderItem): bool
    {
        return $this->captureFinder->findCaptureId($orderItem) !== '';
    }

    public function refund(Item $orderItem, Refund $refund): ProviderRefundResult
    {
        $captureId = $this->captureFinder->findCaptureId($orderItem);
        if ($captureId === '') {
            return ProviderRefundResult::failed('The order has no completed PayPal capture.');
        }

        $currencyCode = strtoupper($orderItem->getCurrencyCode());
        $refundRequest = [
            'amount' => [
                'currency_code' => $currencyCode,
                'value' => OrderRequestBuilder::formatAmount($refund->getGross(), $currencyCode),
            ],
        ];
        if ($refund->creditNoteNumber !== '') {
            $refundRequest['invoice_id'] = $refund->creditNoteNumber;
        }
        if (trim($refund->note) !== '') {
            $refundRequest['note_to_payer'] = mb_substr(trim($refund->note), 0, self::NOTE_TO_PAYER_MAX_LENGTH);
        }

        try {
            $payPalRefund = $this->client->refundCapture($captureId, $refundRequest, $this->createRequestId($captureId, $refund));
        } catch (ApiException $exception) {
            $this->logger->warning('PayPal refused a refund.', [
                'orderItem' => $orderItem->getUid(),
                'refund' => $refund->uid,
                'issue' => $exception->getIssue(),
                'debugId' => $exception->getDebugId(),
            ]);

            $isUncertain = $exception->getStatusCode() === 0 || $exception->getStatusCode() >= 500;

            return ProviderRefundResult::failed(
                $isUncertain ? self::REASON_UNCERTAIN : ($exception->getIssue() ?: $exception->getMessage())
            );
        }

        $payPalRefundId = (string)($payPalRefund['id'] ?? '');
        $status = (string)($payPalRefund['status'] ?? '');

        return match (true) {
            $payPalRefundId === '' => ProviderRefundResult::failed(self::REASON_UNCERTAIN),
            $status === 'COMPLETED' => ProviderRefundResult::refunded($payPalRefundId),
            $status === 'PENDING' => ProviderRefundResult::pending($payPalRefundId),
            default => ProviderRefundResult::failed(
                trim($status . ' ' . (string)($payPalRefund['status_details']['reason'] ?? ''))
            ),
        };
    }

    /**
     * PayPal answers a repeated request id with the answer of the first
     * request. A refund which may have reached PayPal is sent with the same
     * id again, so it is not paid back twice; after a refusal the next attempt
     * gets a new id, otherwise PayPal would refuse it again. The capture makes
     * the id unique, also for several shops with one PayPal account.
     */
    private function createRequestId(string $captureId, Refund $refund): string
    {
        $refusals = array_filter(
            $this->orderChangeRepository->findByOrderItem($refund->orderItemUid),
            static fn(OrderChange $orderChange): bool => $orderChange->type === OrderChangeType::REFUND_EXECUTION
                && $orderChange->subject === $refund->getOrderChangeSubject()
                && $orderChange->newValue === RefundExecutionOutcome::Failed->value
                && ($orderChange->data['reason'] ?? '') !== self::REASON_UNCERTAIN
        );

        return 'refund-' . $captureId . '-' . $refund->uid . '-' . count($refusals);
    }
}
