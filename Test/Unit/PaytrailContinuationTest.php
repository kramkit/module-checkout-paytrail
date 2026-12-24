<?php
declare(strict_types=1);

namespace KramKit\CheckoutPaytrail\Test\Unit;

use KramKit\CheckoutPaytrail\Model\PaytrailContinuation;
use Magento\Catalog\Model\Product;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\TestCase;

class PaytrailContinuationTest extends TestCase
{
    private const STORE = 3;
    private const QUOTE = 78;
    private const METHOD = 'paytrail';
    private array $sessionHandoffs = [];

    public function testListsTheHostedMethodAndChecksItsStoreConfiguration(): void
    {
        $bridge = $this->bridge();
        self::assertSame(['paytrail' => 'Paytrail'], $bridge->labels());
        self::assertTrue($bridge->available(self::METHOD, self::STORE));
        self::assertFalse($bridge->available(self::METHOD, self::STORE + 1));
        self::assertFalse($bridge->available('paytrail_cc_vault', self::STORE));
        self::assertFalse($this->bridge(enabled: false)->available(self::METHOD, self::STORE));

        foreach ([
            'active' => '0',
            'skip_bank_selection' => '0',
            'payment_action' => 'authorize',
            'can_initialize' => '0',
            'merchant_id' => '',
            'merchant_secret' => '',
        ] as $key => $value) {
            self::assertFalse($this->bridge(overrides: [$key => $value])->available(self::METHOD, self::STORE), $key);
        }
    }

    public function testOnlySupportsPositiveEurTotalsAndOneOffPurchases(): void
    {
        $bridge = $this->bridge();
        self::assertTrue($bridge->supports($this->quote(), self::METHOD));
        self::assertTrue($bridge->supports($this->quote(total: 0.01), self::METHOD));
        self::assertTrue($bridge->supports($this->quote(total: 999999.98), self::METHOD));
        self::assertFalse($bridge->supports($this->quote(total: 999999.99), self::METHOD));
        self::assertFalse($bridge->supports($this->quote(total: 0), self::METHOD));
        self::assertFalse($bridge->supports($this->quote(currency: 'GBP'), self::METHOD));
        self::assertFalse($bridge->supports($this->quote(recurring: true), self::METHOD));
        self::assertFalse($bridge->supports($this->quote(schedule: 5), self::METHOD));
    }

    public function testHandoffRequiresTheMatchingPendingOrderAndCanBeClaimedOnce(): void
    {
        $bridge = $this->bridge($this->order());
        $handoff = $bridge->prepare($this->quote(), self::METHOD);
        $token = $handoff['params']['handoff'];
        self::assertSame('kramkitpaytrail/payment/start', $handoff['route']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{48}$/D', $token);
        self::assertFalse($bridge->claim(str_repeat('b', 48), self::STORE));
        self::assertFalse($bridge->claim($token, self::STORE + 1));
        self::assertTrue($bridge->claim($token, self::STORE));
        self::assertFalse($bridge->claim($token, self::STORE));
    }

    public function testUnmatchedOrdersAndAlreadyStartedPaymentsAreRejected(): void
    {
        foreach ([
            $this->order(id: 0),
            $this->order(quoteId: 99),
            $this->order(storeId: 9),
            $this->order(state: Order::STATE_PROCESSING),
            $this->order(method: 'checkmo'),
            $this->order(alreadyStarted: true),
        ] as $order) {
            $bridge = $this->bridge($order);
            $handoff = $bridge->prepare($this->quote(), self::METHOD);
            self::assertFalse($bridge->claim($handoff['params']['handoff'], self::STORE));
        }
    }

    public function testPrepareFailsBeforeAnOrderIsPlacedWhenTheQuoteIsIneligible(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('This payment method is no longer available.');
        $this->bridge()->prepare($this->quote(active: false), self::METHOD);
    }

    private function bridge(?Order $order = null, array $overrides = [], bool $enabled = true): PaytrailContinuation
    {
        $modules = $this->createStub(Manager::class);
        $modules->method('isEnabled')->willReturnCallback(
            static fn (string $module): bool => $module === 'Paytrail_PaymentService' && $enabled
        );
        $settings = $overrides + [
            'active' => '1',
            'skip_bank_selection' => '1',
            'payment_action' => 'authorize_capture',
            'can_initialize' => '1',
            'merchant_id' => 'configured',
            'merchant_secret' => 'configured',
        ];
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(
            static fn (string $path, string $scope, int $store): ?string =>
                $scope === ScopeInterface::SCOPE_STORE && $store === self::STORE && str_starts_with($path, 'payment/paytrail/')
                    ? ($settings[substr($path, strlen('payment/paytrail/'))] ?? null)
                    : null
        );
        $session = $this->createStub(Session::class);
        $session->method('getLastRealOrder')->willReturn($order);
        $session->method('__call')->willReturnCallback(function (string $method, array $args) {
            if ($method === 'setData') {
                $this->sessionHandoffs[$args[0]] = $args[1];
            }
            return null;
        });
        $session->method('getData')->willReturnCallback(function (string $key, bool $clear = false): ?array {
            $handoff = $this->sessionHandoffs[$key] ?? null;
            if ($clear) {
                unset($this->sessionHandoffs[$key]);
            }
            return $handoff;
        });

        return new PaytrailContinuation($modules, $config, $session);
    }

    private function quote(
        bool $active = true,
        string $currency = 'EUR',
        float $total = 19.95,
        bool $recurring = false,
        int $schedule = 0
    ): Quote {
        $product = $this->createStub(Product::class);
        $product->method('getData')->willReturnMap([['recurring_payment_schedule', null, $schedule]]);
        $item = $this->createStub(Item::class);
        $item->method('getProduct')->willReturn($product);
        $quote = $this->createStub(Quote::class);
        $quote->method('getId')->willReturn(self::QUOTE);
        $quote->method('getStoreId')->willReturn(self::STORE);
        $quote->method('getIsActive')->willReturn($active);
        $quote->method('getAllItems')->willReturn([$item]);
        $quote->method('getData')->willReturnMap([['recurring_payment_flag', null, $recurring]]);
        $quote->method('__call')->willReturnMap([
            ['getQuoteCurrencyCode', [], $currency],
            ['getGrandTotal', [], $total],
        ]);
        return $quote;
    }

    private function order(
        int $id = 10,
        int $quoteId = self::QUOTE,
        int $storeId = self::STORE,
        string $state = Order::STATE_PENDING_PAYMENT,
        string $method = self::METHOD,
        bool $alreadyStarted = false
    ): Order {
        $payment = $this->createStub(Payment::class);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('getAdditionalInformation')->willReturn($alreadyStarted ? self::METHOD : null);
        $order = $this->createStub(Order::class);
        $order->method('getEntityId')->willReturn($id);
        $order->method('getStoreId')->willReturn($storeId);
        $order->method('getQuoteId')->willReturn($quoteId);
        $order->method('getState')->willReturn($state);
        $order->method('getOrderCurrencyCode')->willReturn('EUR');
        $order->method('getGrandTotal')->willReturn(19.95);
        $order->method('getPayment')->willReturn($payment);
        return $order;
    }
}
