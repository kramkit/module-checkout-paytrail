<?php
declare(strict_types=1);

namespace KramKit\CheckoutPaytrail\Model;

use KramKit\Checkout\Api\CartEligibilityInterface;
use KramKit\Checkout\Api\PaymentContinuationInterface;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Manager;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use Magento\Store\Model\ScopeInterface;

class PaytrailContinuation implements PaymentContinuationInterface, CartEligibilityInterface
{
    public const CODE = 'paytrail';
    private const METHOD_CONFIG = 'payment/paytrail/';
    private const SESSION_KEY = 'kramkit_paytrail_handoff';

    public function __construct(
        private readonly Manager $modules,
        private readonly ScopeConfigInterface $config,
        private readonly Session $session
    ) {
    }

    public function labels(): array
    {
        return [self::CODE => (string)__('Paytrail')];
    }

    public function available(string $code, int $storeId): bool
    {
        return $code === self::CODE
            && $this->modules->isEnabled('Paytrail_PaymentService')
            && $this->value('active', $storeId) === '1'
            && $this->value('skip_bank_selection', $storeId) === '1'
            && $this->value('payment_action', $storeId) === 'authorize_capture'
            && $this->value('can_initialize', $storeId) === '1'
            && $this->value('merchant_id', $storeId) !== ''
            && $this->value('merchant_secret', $storeId) !== '';
    }

    public function supports(Quote $quote, string $code): bool
    {
        if ($code !== self::CODE || !$this->supportsAmount((string)$quote->getQuoteCurrencyCode(), (float)$quote->getGrandTotal())
            || $quote->getData('recurring_payment_flag')
        ) {
            return false;
        }

        foreach ($quote->getAllItems() as $item) {
            if ((int)$item->getProduct()->getData('recurring_payment_schedule') > 0) {
                return false;
            }
        }
        return true;
    }

    public function prepare(Quote $quote, string $code): array
    {
        $storeId = (int)$quote->getStoreId();
        $quoteId = (int)$quote->getId();
        if ($quoteId <= 0 || !$quote->getIsActive() || !$this->available($code, $storeId) || !$this->supports($quote, $code)) {
            throw new LocalizedException(__('This payment method is no longer available.'));
        }

        $token = bin2hex(random_bytes(24));
        $this->session->setData(self::SESSION_KEY, ['token' => $token, 'quote' => $quoteId, 'store' => $storeId]);
        return ['route' => 'kramkitpaytrail/payment/start', 'params' => ['handoff' => $token]];
    }

    /** Claim the prepared handoff only for the pending order in this checkout session. */
    public function claim(string $token, int $storeId): bool
    {
        $handoff = $this->session->getData(self::SESSION_KEY);
        if (!is_array($handoff) || ($handoff['store'] ?? null) !== $storeId
            || !is_string($handoff['token'] ?? null) || !hash_equals($handoff['token'], $token)
            || !$this->available(self::CODE, $storeId)
        ) {
            return false;
        }

        $order = $this->session->getLastRealOrder();
        if (!$order->getEntityId() || (int)$order->getStoreId() !== $storeId
            || (int)$order->getQuoteId() !== ($handoff['quote'] ?? null)
            || $order->getState() !== Order::STATE_PENDING_PAYMENT
            || !$this->supportsAmount((string)$order->getOrderCurrencyCode(), (float)$order->getGrandTotal())
        ) {
            return false;
        }

        $payment = $order->getPayment();
        if (!$payment || $payment->getMethod() !== self::CODE
            || $payment->getAdditionalInformation('selected_payment_method')
        ) {
            return false;
        }

        $this->session->getData(self::SESSION_KEY, true);
        return true;
    }

    private function supportsAmount(string $currency, float $total): bool
    {
        $cents = round($total * 100);
        return $currency === 'EUR' && $cents >= 1 && $cents <= 99999998;
    }

    private function value(string $setting, int $storeId): string
    {
        return trim((string)$this->config->getValue(self::METHOD_CONFIG . $setting, ScopeInterface::SCOPE_STORE, $storeId));
    }
}
