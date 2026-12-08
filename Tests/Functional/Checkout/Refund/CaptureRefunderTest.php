<?php

declare(strict_types=1);

namespace Extcode\CartPaypal\Tests\Functional\Checkout\Refund;

/*
 * This file is part of the package extcode/cart-paypal.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

use Extcode\Cart\Domain\Model\Order\Item;
use Extcode\Cart\Domain\Order\Fulfillment\Refund\Refund;
use Extcode\Cart\Domain\Order\Fulfillment\Refund\RefundExecutionOutcome;
use Extcode\Cart\Domain\Order\Fulfillment\Refund\RefundExecutionResult;
use Extcode\Cart\Domain\Order\Fulfillment\Refund\RefundExecutionService;
use Extcode\Cart\Domain\Order\Fulfillment\Refund\RefundLine;
use Extcode\Cart\Domain\Order\Fulfillment\Refund\RefundLineType;
use Extcode\Cart\Domain\Order\Fulfillment\Refund\RefundRepository;
use Extcode\Cart\Domain\Order\Fulfillment\Refund\RefundStatus;
use Extcode\Cart\Domain\Repository\Order\ItemRepository;
use Extcode\Cart\Event\Order\CollectRefundProvidersEvent;
use Extcode\CartPaypal\Checkout\Refund\CaptureFinder;
use Extcode\CartPaypal\Checkout\Refund\CaptureRefunder;
use Extcode\CartPaypal\EventListener\Order\Refund\AddRefundProvider;
use Extcode\CartPaypal\EventListener\Order\Refund\ExecuteRefund;
use Extcode\CartPaypal\Tests\Functional\AbstractPayPalTestCase;
use Extcode\PaypalTest\Http\PayPalApiMock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Executes refunds via the services of cart, like the backend module does.
 */
#[CoversClass(CaptureRefunder::class)]
#[CoversClass(CaptureFinder::class)]
#[CoversClass(AddRefundProvider::class)]
#[CoversClass(ExecuteRefund::class)]
final class CaptureRefunderTest extends AbstractPayPalTestCase
{
    private const REFUND_PATH = '/v2/payments/captures/' . self::CAPTURE_ID . '/refund';

    protected function setUp(): void
    {
        parent::setUp();

        $this->addTransaction('paid');
        $this->get(ConnectionPool::class)
            ->getConnectionForTable('tx_cart_domain_model_order_transaction')
            ->update('tx_cart_domain_model_order_transaction', ['note' => self::CAPTURE_ID], ['uid' => 1]);
        $this->setPaymentStatus('paid');
    }

    #[Test]
    public function aPaidOrderIsRefundedViaPayPal(): void
    {
        self::assertSame([CaptureRefunder::REFUND_PROVIDER => 'PayPal'], $this->collectRefundProviders());
    }

    #[Test]
    public function anOrderWithoutCompletedCaptureIsNotRefundedViaPayPal(): void
    {
        $this->get(ConnectionPool::class)
            ->getConnectionForTable('tx_cart_domain_model_order_transaction')
            ->update('tx_cart_domain_model_order_transaction', ['status' => 'pending'], ['uid' => 1]);

        self::assertSame([], $this->collectRefundProviders());
    }

    #[Test]
    public function aCompletedRefundOfPayPalRefundsTheRefund(): void
    {
        $refund = $this->storeRefund('GS-1', 'Sorry for the scratch.');
        PayPalApiMock::addAccessToken();
        PayPalApiMock::addResponse('POST', self::REFUND_PATH, 201, ['id' => 'PAYPAL-REFUND-1', 'status' => 'COMPLETED']);

        $result = $this->execute($refund);

        self::assertSame(RefundExecutionOutcome::Refunded, $result->outcome);
        $storedRefund = $this->getRefundRepository()->findByUid($refund->uid);
        self::assertSame(RefundStatus::REFUNDED, $storedRefund?->status);
        self::assertSame('PAYPAL-REFUND-1', $storedRefund->transactionId);

        $request = PayPalApiMock::getRequests(self::REFUND_PATH)[0];
        self::assertSame('refund-' . self::CAPTURE_ID . '-' . $refund->uid . '-0', $request->getHeaderLine('PayPal-Request-Id'));
        self::assertSame(
            [
                'amount' => ['currency_code' => 'EUR', 'value' => '19.00'],
                'invoice_id' => 'GS-1',
                'note_to_payer' => 'Sorry for the scratch.',
            ],
            json_decode((string)$request->getBody(), true)
        );
    }

    #[Test]
    public function aPendingRefundOfPayPalStaysPendingWithItsId(): void
    {
        $refund = $this->storeRefund();
        PayPalApiMock::addAccessToken();
        PayPalApiMock::addResponse('POST', self::REFUND_PATH, 201, ['id' => 'PAYPAL-REFUND-1', 'status' => 'PENDING']);

        self::assertSame(RefundExecutionOutcome::Pending, $this->execute($refund)->outcome);
        self::assertSame('PAYPAL-REFUND-1', $this->getRefundRepository()->findByUid($refund->uid)?->transactionId);
        self::assertArrayNotHasKey('invoice_id', json_decode((string)PayPalApiMock::getRequests(self::REFUND_PATH)[0]->getBody(), true));
    }

    #[Test]
    public function aRefusedRefundIsSentWithANewRequestIdNextTime(): void
    {
        $refund = $this->storeRefund();
        PayPalApiMock::addAccessToken();
        PayPalApiMock::addResponse('POST', self::REFUND_PATH, 422, [
            'name' => 'UNPROCESSABLE_ENTITY',
            'details' => [['issue' => 'REFUND_FAILED_INSUFFICIENT_FUNDS']],
        ]);
        PayPalApiMock::addResponse('POST', self::REFUND_PATH, 201, ['id' => 'PAYPAL-REFUND-1', 'status' => 'COMPLETED']);

        $refused = $this->execute($refund);
        $refunded = $this->execute($refund);

        self::assertSame(RefundExecutionOutcome::Failed, $refused->outcome);
        self::assertSame('REFUND_FAILED_INSUFFICIENT_FUNDS', $refused->reason);
        self::assertSame(RefundExecutionOutcome::Refunded, $refunded->outcome);
        self::assertSame(
            ['refund-' . self::CAPTURE_ID . '-' . $refund->uid . '-0', 'refund-' . self::CAPTURE_ID . '-' . $refund->uid . '-1'],
            array_map(
                static fn($request): string => $request->getHeaderLine('PayPal-Request-Id'),
                PayPalApiMock::getRequests(self::REFUND_PATH)
            )
        );
    }

    #[Test]
    public function aRefundWithoutAnswerIsSentWithTheSameRequestIdAgain(): void
    {
        $refund = $this->storeRefund();
        PayPalApiMock::addAccessToken();
        PayPalApiMock::addResponse('POST', self::REFUND_PATH, 503, ['name' => 'SERVICE_UNAVAILABLE']);
        PayPalApiMock::addResponse('POST', self::REFUND_PATH, 201, ['id' => 'PAYPAL-REFUND-1', 'status' => 'COMPLETED']);

        $uncertain = $this->execute($refund);
        $this->execute($refund);

        self::assertSame(CaptureRefunder::REASON_UNCERTAIN, $uncertain->reason);
        self::assertSame(
            ['refund-' . self::CAPTURE_ID . '-' . $refund->uid . '-0', 'refund-' . self::CAPTURE_ID . '-' . $refund->uid . '-0'],
            array_map(
                static fn($request): string => $request->getHeaderLine('PayPal-Request-Id'),
                PayPalApiMock::getRequests(self::REFUND_PATH)
            ),
            'PayPal answers with the result of the first request, the money is not paid back twice.'
        );
    }

    /**
     * @return array<string, string>
     */
    private function collectRefundProviders(): array
    {
        $event = new CollectRefundProvidersEvent($this->getOrderItem());
        $this->get(EventDispatcherInterface::class)->dispatch($event);

        return $event->getRefundProviders();
    }

    private function execute(Refund $refund): RefundExecutionResult
    {
        $refundExecutionService = $this->get(RefundExecutionService::class);
        self::assertInstanceOf(RefundExecutionService::class, $refundExecutionService);

        return $refundExecutionService->execute($refund, $this->getOrderItem(), CaptureRefunder::REFUND_PROVIDER);
    }

    private function storeRefund(string $creditNoteNumber = '', string $note = ''): Refund
    {
        $refundRepository = $this->getRefundRepository();
        $refundUid = $refundRepository->add(new Refund(
            orderItemUid: 1,
            status: RefundStatus::PENDING,
            lines: [new RefundLine(RefundLineType::Free, 19.00, 19.00, 0.0, 0, 'Goodwill')],
            creditNoteNumber: $creditNoteNumber,
            note: $note,
        ));

        return $refundRepository->findByUid($refundUid) ?? self::fail('The refund was not stored.');
    }

    private function getRefundRepository(): RefundRepository
    {
        $refundRepository = $this->get(RefundRepository::class);
        self::assertInstanceOf(RefundRepository::class, $refundRepository);

        return $refundRepository;
    }

    private function getOrderItem(): Item
    {
        $itemRepository = $this->get(ItemRepository::class);
        self::assertInstanceOf(ItemRepository::class, $itemRepository);
        $orderItem = $itemRepository->findByUid(1);
        self::assertInstanceOf(Item::class, $orderItem);

        return $orderItem;
    }
}
