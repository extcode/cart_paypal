<?php

declare(strict_types=1);

namespace Extcode\CartPaypal\EventListener\Order\Refund;

/*
 * This file is part of the package extcode/cart-paypal.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

use Extcode\Cart\Event\Order\ExecuteRefundEvent;
use Extcode\CartPaypal\Checkout\Refund\CaptureRefunder;

final class ExecuteRefund
{
    public function __construct(
        private readonly CaptureRefunder $captureRefunder,
    ) {}

    public function __invoke(ExecuteRefundEvent $event): void
    {
        if ($event->getRefundProvider() === CaptureRefunder::REFUND_PROVIDER) {
            $event->setResult($this->captureRefunder->refund($event->getOrderItem(), $event->getRefund()));
        }
    }
}
