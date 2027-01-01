<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\TestOrder\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\TestOrder\Api\TestSessionController;
use Shopware\Core\Checkout\TestOrder\TestOrderException;
use Shopware\Core\Checkout\TestOrder\TestSessionTokenGenerator;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Capability\AbstractSalesChannelTypeCapabilities;
use Shopware\Core\System\SalesChannel\Capability\SalesChannelTypeCapabilityRegistry;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Clock\NativeClock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TestSessionController::class)]
class TestSessionControllerTest extends TestCase
{
    private const SALES_CHANNEL_ID = '98432def39fc4624b33213a56b8c944d';

    private TestSessionTokenGenerator $tokenGenerator;

    protected function setUp(): void
    {
        $this->tokenGenerator = new TestSessionTokenGenerator('test-secret', new NativeClock(), 'PT15M');
    }

    #[DataProvider('salesChannelTypeProvider')]
    public function testIssuesATokenOfTheActiveSalesChannel(string $typeId): void
    {
        $repository = new StaticEntityRepository([new SalesChannelCollection([$this->salesChannel($typeId)])]);

        $response = (new TestSessionController($repository, $this->tokenGenerator, new SalesChannelTypeCapabilityRegistry([])))->create(self::SALES_CHANNEL_ID, Context::createDefaultContext());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($body);
        static::assertSame(['token', 'expiresAt'], array_keys($body));
        static::assertIsString($body['token']);
        static::assertIsString($body['expiresAt']);
        $this->tokenGenerator->verify($body['token'], self::SALES_CHANNEL_ID);
        $expiresAt = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $body['expiresAt']);
        static::assertInstanceOf(\DateTimeImmutable::class, $expiresAt);
        static::assertSame(explode('.', $body['token'])[0], (string) $expiresAt->getTimestamp());

        static::assertEquals([new EqualsFilter('active', true)], $repository->searchedCriteria[0]->getFilters());
    }

    public static function salesChannelTypeProvider(): \Generator
    {
        yield 'a storefront' => [Defaults::SALES_CHANNEL_TYPE_STOREFRONT];
        yield 'a headless sales channel' => [Defaults::SALES_CHANNEL_TYPE_API];
    }

    public function testAnUnknownSalesChannelIsNotFound(): void
    {
        $controller = new TestSessionController(new StaticEntityRepository([new SalesChannelCollection()]), $this->tokenGenerator, new SalesChannelTypeCapabilityRegistry([]));

        $this->expectExceptionObject(TestOrderException::testSessionSalesChannelNotFound(self::SALES_CHANNEL_ID));

        $controller->create(self::SALES_CHANNEL_ID, Context::createDefaultContext());
    }

    public function testASalesChannelTypeThatAnExtensionDeclaresTransactionalGetsAToken(): void
    {
        $typeId = Uuid::randomHex();
        $capabilityRegistry = new SalesChannelTypeCapabilityRegistry([
            new class($typeId) extends AbstractSalesChannelTypeCapabilities {
                public function __construct(private readonly string $salesChannelTypeId)
                {
                }

                public function getSalesChannelTypeId(): string
                {
                    return $this->salesChannelTypeId;
                }

                public function isTransactional(): bool
                {
                    return true;
                }
            },
        ]);
        $repository = new StaticEntityRepository([new SalesChannelCollection([
            $this->salesChannel($typeId),
        ])]);

        $response = (new TestSessionController($repository, $this->tokenGenerator, $capabilityRegistry))->create(self::SALES_CHANNEL_ID, Context::createDefaultContext());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($body);
        static::assertIsString($body['token']);
        $this->tokenGenerator->verify($body['token'], self::SALES_CHANNEL_ID);
    }

    public function testASalesChannelWithoutCheckoutGetsNoTestSession(): void
    {
        $repository = new StaticEntityRepository([new SalesChannelCollection([
            $this->salesChannel(Defaults::SALES_CHANNEL_TYPE_PRODUCT_COMPARISON),
        ])]);

        $this->expectExceptionObject(TestOrderException::testSessionSalesChannelWithoutCheckout(self::SALES_CHANNEL_ID));

        (new TestSessionController($repository, $this->tokenGenerator, new SalesChannelTypeCapabilityRegistry([])))->create(self::SALES_CHANNEL_ID, Context::createDefaultContext());
    }

    private function salesChannel(string $typeId): SalesChannelEntity
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(self::SALES_CHANNEL_ID);
        $salesChannel->setTypeId($typeId);

        return $salesChannel;
    }
}
