<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Customer\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerException;
use Shopware\Core\Checkout\Customer\Extension\CustomerRecoveryIsExpiredRouteExtension;
use Shopware\Core\Checkout\Customer\SalesChannel\CustomerRecoveryIsExpiredResponse;
use Shopware\Core\Checkout\Customer\SalesChannel\CustomerRecoveryIsExpiredRoute;
use Shopware\Core\Checkout\Customer\Service\CustomerRecoveryService;
use Shopware\Core\Framework\Extensions\ExtensionDispatcher;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\Framework\Validation\DataValidator;
use Shopware\Core\Test\Generator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CustomerRecoveryIsExpiredRoute::class)]
class CustomerRecoveryIsExpiredRouteTest extends TestCase
{
    private const TOKEN = 'Ynp1oKlXNlLRnjTHVCXBSLnFmQCLLbNe';

    public function testReportsTheExpiryOfTheSubmittedToken(): void
    {
        $context = Generator::generateSalesChannelContext();

        $recoveryService = $this->createMock(CustomerRecoveryService::class);
        $recoveryService->expects($this->once())
            ->method('isTokenExpired')
            ->with(self::TOKEN, $context->getContext())
            ->willReturn(true);

        $response = $this->createRoute($recoveryService)->load(new RequestDataBag(['hash' => self::TOKEN]), $context);

        static::assertTrue($response->isExpired());
    }

    public function testPassesOnTheExceptionForAnUnknownToken(): void
    {
        $recoveryService = static::createStub(CustomerRecoveryService::class);
        $recoveryService->method('isTokenExpired')->willThrowException(CustomerException::customerNotFoundByHash());

        $this->expectExceptionObject(CustomerException::customerNotFoundByHash());

        $this->createRoute($recoveryService)->load(new RequestDataBag(['hash' => self::TOKEN]), Generator::generateSalesChannelContext());
    }

    public function testPublishesExtension(): void
    {
        $data = new RequestDataBag();
        $context = Generator::generateSalesChannelContext();
        $response = new CustomerRecoveryIsExpiredResponse(false);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('customer-recovery-is-expired-route.load.pre', static function (CustomerRecoveryIsExpiredRouteExtension $extension) use ($data, $context, $response): void {
            static::assertSame(['data' => $data, 'context' => $context], $extension->getParams());

            $extension->result = $response;
            $extension->stopPropagation();
        });

        $route = new CustomerRecoveryIsExpiredRoute(
            static::createStub(EventDispatcherInterface::class),
            static::createStub(DataValidator::class),
            new ExtensionDispatcher($dispatcher),
            static::createStub(CustomerRecoveryService::class),
        );

        static::assertSame($response, $route->load($data, $context));
    }

    private function createRoute(CustomerRecoveryService $recoveryService): CustomerRecoveryIsExpiredRoute
    {
        return new CustomerRecoveryIsExpiredRoute(
            static::createStub(EventDispatcherInterface::class),
            static::createStub(DataValidator::class),
            new ExtensionDispatcher(new EventDispatcher()),
            $recoveryService,
        );
    }
}
