<?php
declare(strict_types=1);

namespace KramKit\CheckoutPaytrail\Test\Unit;

use KramKit\CheckoutPaytrail\Controller\Payment\Start;
use KramKit\CheckoutPaytrail\Model\PaytrailContinuation;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\App\Response\HttpFactory as HttpResponseFactory;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Serialize\Serializer\Json as JsonSerializer;
use Magento\Framework\Translate\InlineInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use Paytrail\PaymentService\Controller\Redirect\Index as PaytrailRedirect;
use Paytrail\PaymentService\Controller\Redirect\IndexFactory as PaytrailRedirectFactory;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class StartTest extends TestCase
{
    private const HANDOFF = '37d2889daab456d6efadcaf3190388ef9ba89e9c9876ec27';
    private const HOSTED = 'https://pay.paytrail.com/pay/transaction-test';

    public function testRedirectsFromTheNativeResultUsingTheHostedSelection(): void
    {
        $result = ['success' => true, 'data' => 'redirect', 'redirect' => self::HOSTED];
        $controller = $this->controller($result, expectedUrl: self::HOSTED);
        $controller->execute();
    }

    public function testRejectsFailedUnexpectedAndForeignResponses(): void
    {
        foreach ([
            ['success' => false, 'data' => 'redirect', 'redirect' => self::HOSTED],
            ['success' => true, 'data' => '<form/>', 'redirect' => self::HOSTED],
            ['success' => true, 'data' => 'redirect', 'redirect' => 'https://checkout.example/pay'],
            ['success' => true, 'data' => 'redirect', 'redirect' => 'http://pay.paytrail.com/pay/transaction-test'],
            ['success' => true, 'data' => 'redirect', 'redirect' => 'https://pay.paytrail.com@checkout.example/pay'],
        ] as $result) {
            $this->controller($result)->execute();
        }
    }

    public function testNeverCallsTheProviderForUnclaimedOrCustomizedHandoffs(): void
    {
        $this->controller(null)->execute();
        $this->controller(null, customRedirect: 'https://checkout.example/return')->execute();
    }

    private function controller(
        ?array $payload,
        ?string $expectedUrl = null,
        ?string $customRedirect = null
    ): Start {
        $request = (new ReflectionClass(HttpRequest::class))->newInstanceWithoutConstructor();
        $request->setParam('handoff', self::HANDOFF);
        $request->setParam('custom_redirect_url', $customRedirect);
        $request->setParam('preselected_payment_method_id', 'other');

        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(3);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $continuation = $this->createMock(PaytrailContinuation::class);
        if ($customRedirect !== null) {
            $continuation->expects(self::never())->method('claim');
        } else {
            $continuation->expects(self::once())->method('claim')->with(self::HANDOFF, 3)->willReturn($payload !== null);
        }

        $paytrailRedirect = $this->createMock(PaytrailRedirectFactory::class);
        $httpResponse = $this->createStub(HttpResponseFactory::class);
        if ($payload === null) {
            $paytrailRedirect->expects(self::never())->method('create');
        } else {
            $result = new Json($this->createStub(InlineInterface::class), new JsonSerializer());
            $result->setData($payload);
            $action = $this->createMock(PaytrailRedirect::class);
            $action->expects(self::once())->method('execute')->willReturn($result);
            $paytrailRedirect->expects(self::once())->method('create')->willReturnCallback(
                function (array $arguments) use ($action, $request): PaytrailRedirect {
                    $delegatedRequest = $arguments['request'];
                    self::assertNotSame($request, $delegatedRequest);
                    self::assertSame('1', $delegatedRequest->getParam('is_ajax'));
                    self::assertSame('paytrail', $delegatedRequest->getParam('preselected_payment_method_id'));
                    self::assertSame('other', $request->getParam('preselected_payment_method_id'));
                    return $action;
                }
            );
            $response = $this->createMock(HttpResponse::class);
            $response->expects(self::once())->method('setBody')->with(json_encode($payload));
            $response->method('getBody')->willReturn(json_encode($payload));
            $httpResponse->method('create')->willReturn($response);
        }

        $redirect = $this->createMock(Redirect::class);
        $redirect->method('setHeader')->willReturnSelf();
        $redirectFactory = $this->createStub(RedirectFactory::class);
        $redirectFactory->method('create')->willReturn($redirect);
        $messages = $this->createMock(ManagerInterface::class);
        if ($expectedUrl !== null) {
            $redirect->expects(self::once())->method('setUrl')->with($expectedUrl)->willReturnSelf();
            $redirect->expects(self::never())->method('setPath');
            $messages->expects(self::never())->method('addErrorMessage');
        } else {
            $redirect->expects(self::never())->method('setUrl');
            $redirect->expects(self::once())->method('setPath')->with('checkout/cart')->willReturnSelf();
            $messages->expects(self::once())->method('addErrorMessage');
        }

        return new Start($request, $stores, $continuation, $paytrailRedirect, $httpResponse, $redirectFactory, $messages);
    }
}
