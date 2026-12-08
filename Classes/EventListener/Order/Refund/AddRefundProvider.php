<?php

declare(strict_types=1);

namespace Extcode\CartPaypal\EventListener\Order\Refund;

/*
 * This file is part of the package extcode/cart-paypal.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

use Extcode\Cart\Event\Order\CollectRefundProvidersEvent;
use Extcode\CartPaypal\Checkout\Refund\CaptureRefunder;

/**
 * Offers to refund orders paid with PayPal at PayPal.
 */
final class AddRefundProvider
{
    public function __construct(
        private readonly CaptureRefunder $captureRefunder,
    ) {}

    public function __invoke(CollectRefundProvidersEvent $event): void
    {
        if ($this->captureRefunder->canRefund($event->getOrderItem())) {
            $event->addRefundProvider(CaptureRefunder::REFUND_PROVIDER, 'PayPal');
        }
    }
}
