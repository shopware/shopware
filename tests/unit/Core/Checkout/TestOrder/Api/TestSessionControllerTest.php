<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\TestOrder\Api;

use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Constraint\StrictValidAt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\TestOrder\Api\TestSessionController;
use Shopware\Core\Checkout\TestOrder\TestOrderException;
use Shopware\Core\Checkout\TestOrder\TestSessionTokenGenerator;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataValidator;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\Capability\AbstractSalesChannelTypeCapabilities;
use Shopware\Core\System\SalesChannel\Capability\SalesChannelTypeCapabilityRegistry;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Validator\Validation;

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
        $key = InMemory::plainText(str_repeat('test-secret-', 6));

        $this->tokenGenerator = new TestSessionTokenGenerator(
            Configuration::forSymmetricSigner(new Sha256(), $key)
                ->withValidationConstraints(new SignedWith(new Sha256(), $key), new StrictValidAt(new NativeClock())),
            new DataValidator(Validation::createValidator()),
            'PT15M',
        );
    }

    public function testIssuesATokenOfTheSalesChannelWithAStartUrlPerDomain(): void
    {
        $repository = new StaticEntityRepository([new SalesChannelCollection([
            $this->salesChannel(Defaults::SALES_CHANNEL_TYPE_STOREFRONT, new SalesChannelDomainCollection([
                $this->domain('domain-de', 'https://shop.example/de/'),
                $this->domain('domain-en', 'https://shop.example'),
            ])),
        ])]);

        $response = (new TestSessionController($repository, $this->tokenGenerator, new SalesChannelTypeCapabilityRegistry([])))->create(self::SALES_CHANNEL_ID, Context::createDefaultContext());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($body);
        static::assertSame([
            ['id' => 'domain-de', 'url' => 'https://shop.example/de/', 'startUrl' => 'https://shop.example/de/test-session/start'],
            ['id' => 'domain-en', 'url' => 'https://shop.example', 'startUrl' => 'https://shop.example/test-session/start'],
        ], $body['domains']);

        static::assertIsString($body['token']);
        static::assertIsString($body['expiresAt']);
        $token = $this->tokenGenerator->verify($body['token'], self::SALES_CHANNEL_ID);
        $expiresAt = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $body['expiresAt']);
        static::assertInstanceOf(\DateTimeImmutable::class, $expiresAt);
        static::assertInstanceOf(\DateTimeImmutable::class, $token->exp);
        static::assertSame($token->exp->getTimestamp(), $expiresAt->getTimestamp());

        static::assertEquals([new FieldSorting('url')], $repository->searchedCriteria[0]->getAssociation('domains')->getSorting());
    }

    public function testASalesChannelWithoutDomainsGetsATokenWithoutStartUrls(): void
    {
        $repository = new StaticEntityRepository([new SalesChannelCollection([
            $this->salesChannel(Defaults::SALES_CHANNEL_TYPE_STOREFRONT, new SalesChannelDomainCollection()),
        ])]);

        $response = (new TestSessionController($repository, $this->tokenGenerator, new SalesChannelTypeCapabilityRegistry([])))->create(self::SALES_CHANNEL_ID, Context::createDefaultContext());

        static::assertStringContainsString('"domains":[]', (string) $response->getContent());
    }

    public function testAnUnknownSalesChannelIsNotFound(): void
    {
        $controller = new TestSessionController(new StaticEntityRepository([new SalesChannelCollection()]), $this->tokenGenerator, new SalesChannelTypeCapabilityRegistry([]));

        $this->expectExceptionObject(TestOrderException::testSessionSalesChannelNotFound(self::SALES_CHANNEL_ID));

        $controller->create(self::SALES_CHANNEL_ID, Context::createDefaultContext());
    }

    /**
     * A headless frontend has no start route; it sends the token in the Store API header.
     */
    public function testAHeadlessSalesChannelGetsATokenWithoutStartUrls(): void
    {
        $repository = new StaticEntityRepository([new SalesChannelCollection([
            $this->salesChannel(Defaults::SALES_CHANNEL_TYPE_API, new SalesChannelDomainCollection([
                $this->domain('domain-headless', 'https://headless.example'),
            ])),
        ])]);

        $response = (new TestSessionController($repository, $this->tokenGenerator, new SalesChannelTypeCapabilityRegistry([])))->create(self::SALES_CHANNEL_ID, Context::createDefaultContext());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($body);
        static::assertSame([], $body['domains']);
        static::assertIsString($body['token']);
        static::assertSame(self::SALES_CHANNEL_ID, $this->tokenGenerator->verify($body['token'], self::SALES_CHANNEL_ID)->salesChannelId);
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
            $this->salesChannel($typeId, new SalesChannelDomainCollection()),
        ])]);

        $response = (new TestSessionController($repository, $this->tokenGenerator, $capabilityRegistry))->create(self::SALES_CHANNEL_ID, Context::createDefaultContext());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($body);
        static::assertIsString($body['token']);
        static::assertSame(self::SALES_CHANNEL_ID, $this->tokenGenerator->verify($body['token'], self::SALES_CHANNEL_ID)->salesChannelId);
    }

    public function testADomainWithoutAnHttpUrlGetsNoStartUrl(): void
    {
        $repository = new StaticEntityRepository([new SalesChannelCollection([
            $this->salesChannel(Defaults::SALES_CHANNEL_TYPE_STOREFRONT, new SalesChannelDomainCollection([
                $this->domain('domain-script', 'javascript:alert(1)'),
                $this->domain('domain-en', 'https://shop.example'),
            ])),
        ])]);

        $response = (new TestSessionController($repository, $this->tokenGenerator, new SalesChannelTypeCapabilityRegistry([])))->create(self::SALES_CHANNEL_ID, Context::createDefaultContext());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($body);
        static::assertSame(
            [['id' => 'domain-en', 'url' => 'https://shop.example', 'startUrl' => 'https://shop.example/test-session/start']],
            $body['domains'],
        );
    }

    public function testASalesChannelWithoutCheckoutGetsNoTestSession(): void
    {
        $repository = new StaticEntityRepository([new SalesChannelCollection([
            $this->salesChannel(Defaults::SALES_CHANNEL_TYPE_PRODUCT_COMPARISON, new SalesChannelDomainCollection()),
        ])]);

        $this->expectExceptionObject(TestOrderException::testSessionSalesChannelWithoutCheckout(self::SALES_CHANNEL_ID));

        (new TestSessionController($repository, $this->tokenGenerator, new SalesChannelTypeCapabilityRegistry([])))->create(self::SALES_CHANNEL_ID, Context::createDefaultContext());
    }

    private function salesChannel(string $typeId, SalesChannelDomainCollection $domains): SalesChannelEntity
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(self::SALES_CHANNEL_ID);
        $salesChannel->setTypeId($typeId);
        $salesChannel->setDomains($domains);

        return $salesChannel;
    }

    private function domain(string $id, string $url): SalesChannelDomainEntity
    {
        $domain = new SalesChannelDomainEntity();
        $domain->setId($id);
        $domain->setUrl($url);

        return $domain;
    }
}
