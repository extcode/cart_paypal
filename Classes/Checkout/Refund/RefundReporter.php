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
use Extcode\Cart\Domain\Order\Fulfillment\Refund\ReportedRefundService;
use Extcode\Cart\Domain\Order\History\OrderChangeContextFactory;
use Extcode\Cart\Domain\Order\History\OrderChangeSource;
use Psr\Log\LoggerInterface;

/**
 * Stores a refund reported by the webhook PAYMENT.CAPTURE.REFUNDED in cart:
 * a refund made in the PayPal dashboard is created, a refund executed from
 * the backend is confirmed.
 */
final class RefundReporter
{
    public const INITIATOR = 'cart_paypal';

    public function __construct(
        private readonly CaptureFinder $captureFinder,
        private readonly ReportedRefundService $reportedRefundService,
        private readonly OrderChangeContextFactory $orderChangeContextFactory,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @param array $payPalRefund a refund of the Payments v2 API
     */
    public function report(array $payPalRefund): void
    {
        $payPalRefundId = (string)($payPalRefund['id'] ?? '');
        if (($payPalRefund['status'] ?? '') !== 'COMPLETED' || $payPalRefundId === '') {
            // a pending refund is reported again when it is completed
            return;
        }

        $captureId = self::findCaptureId($payPalRefund);
        $orderItem = $this->captureFinder->findOrderItemByCaptureId($captureId);
        if (!$orderItem instanceof Item) {
            // e.g. a refund of another shop using the same PayPal account
            $this->logger->info('Ignored a refund of PayPal for an unknown capture.', [
                'payPalRefundId' => $payPalRefundId,
                'captureId' => $captureId,
            ]);

            return;
        }

        $amount = is_array($payPalRefund['amount'] ?? null) ? $payPalRefund['amount'] : [];
        $gross = (float)($amount['value'] ?? 0);
        if ($gross <= 0.0 || strtoupper((string)($amount['currency_code'] ?? '')) !== strtoupper($orderItem->getCurrencyCode())) {
            $this->logger->error('The amount of a refund of PayPal does not fit the order, the refund has to be checked.', [
                'orderItem' => $orderItem->getUid(),
                'payPalRefundId' => $payPalRefundId,
            ]);

            return;
        }

        $this->reportedRefundService->report(
            (int)$orderItem->getUid(),
            $gross,
            $payPalRefundId,
            'PayPal',
            $this->orderChangeContextFactory->withSource(OrderChangeSource::Api, self::INITIATOR)
        );
    }

    /**
     * The refund links to its capture with the relation "up".
     */
    private static function findCaptureId(array $payPalRefund): string
    {
        foreach (is_array($payPalRefund['links'] ?? null) ? $payPalRefund['links'] : [] as $link) {
            if (is_array($link) && ($link['rel'] ?? '') === 'up') {
                $path = (string)parse_url((string)($link['href'] ?? ''), PHP_URL_PATH);
                if (preg_match('#/v2/payments/captures/([^/]+)$#', $path, $matches) === 1) {
                    return rawurldecode($matches[1]);
                }
            }
        }

        return '';
    }
}
