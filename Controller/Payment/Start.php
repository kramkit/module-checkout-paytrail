<?php
declare(strict_types=1);

namespace KramKit\CheckoutPaytrail\Controller\Payment;

use KramKit\CheckoutPaytrail\Model\PaytrailContinuation;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\HttpFactory as HttpResponseFactory;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Paytrail\PaymentService\Controller\Redirect\IndexFactory as PaytrailRedirectFactory;
use Throwable;

class Start implements HttpGetActionInterface
{
    public function __construct(
        private readonly HttpRequest $request,
        private readonly StoreManagerInterface $stores,
        private readonly PaytrailContinuation $continuation,
        private readonly PaytrailRedirectFactory $paytrailRedirect,
        private readonly HttpResponseFactory $responseFactory,
        private readonly RedirectFactory $redirectFactory,
        private readonly ManagerInterface $messages
    ) {
    }

    public function execute(): Redirect
    {
        $redirect = $this->redirectFactory->create()
            ->setHeader('Cache-Control', 'no-store, private', true)
            ->setHeader('Referrer-Policy', 'no-referrer', true);
        $reference = $this->request->getParam('handoff');
        if (!is_string($reference) || !preg_match('/^[a-f0-9]{48}$/D', $reference)
            || $this->request->getParam('custom_redirect_url') !== null
        ) {
            return $this->toCart($redirect);
        }

        try {
            if (!$this->continuation->claim($reference, (int)$this->stores->getStore()->getId())) {
                return $this->toCart($redirect);
            }

            // The official controller emits JSON even when Paytrail serves the payment page.
            $request = clone $this->request;
            $request->setParams([
                'is_ajax' => '1',
                'preselected_payment_method_id' => PaytrailContinuation::CODE,
            ]);
            $result = $this->paytrailRedirect->create(['request' => $request])->execute();
            if ($result instanceof Json) {
                $response = $this->responseFactory->create();
                $result->renderResult($response);
                $data = json_decode($response->getBody(), true);
                $url = $data['redirect'] ?? null;
                if (($data['success'] ?? false) === true && ($data['data'] ?? null) === 'redirect'
                    && is_string($url) && $this->isHostedUrl($url)
                ) {
                    return $redirect->setUrl($url);
                }
            }
        } catch (Throwable) {
            // The Paytrail controller owns cancellation and cart recovery when initialization fails.
        }

        return $this->toCart($redirect);
    }

    private function isHostedUrl(string $url): bool
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parts = parse_url($url);
        return ($parts['scheme'] ?? null) === 'https'
            && strtolower($parts['host'] ?? '') === 'pay.paytrail.com'
            && !isset($parts['user']) && !isset($parts['pass'])
            && ($parts['port'] ?? 443) === 443;
    }

    private function toCart(Redirect $redirect): Redirect
    {
        $this->messages->addErrorMessage(__('We could not open Paytrail. Please check your order before trying again.'));
        return $redirect->setPath('checkout/cart');
    }
}
