<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\SalesChannel\File\Rendering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Controller\StoreApiMcpServerController;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainEntity;
use Shopware\Core\System\SalesChannel\File\Discovery\SalesChannelFile;
use Shopware\Core\System\SalesChannel\File\Rendering\Extension\SalesChannelFileRenderParametersExtension;
use Shopware\Core\System\SalesChannel\File\Rendering\SalesChannelFileStoreApiMcpSubscriber;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SalesChannelFileStoreApiMcpSubscriber::class)]
class SalesChannelFileStoreApiMcpSubscriberTest extends TestCase
{
    private const APP_URL = 'https://shopware.example.com/';

    private const SALES_CHANNEL_ID = '018f5d4e6a2b7c3d8e9f0a1b2c3d4e5f';

    public function testStoreApiMcpUrlIsAddedForTheAiCatalog(): void
    {
        $currentDomain = $this->createDomain('https://headless.example.com/en/');
        $fallbackDomain = $this->createDomain('https://fallback.example.com');
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator
            ->expects($this->once())
            ->method('generate')
            ->with('store-api.mcp.endpoint', [], UrlGeneratorInterface::ABSOLUTE_PATH)
            ->willReturn('/store-api/_mcp');

        $subscriber = new SalesChannelFileStoreApiMcpSubscriber($urlGenerator, self::APP_URL, self::switchedOn());
        $extension = new SalesChannelFileRenderParametersExtension(
            $this->createSalesChannelFile('.well-known/ai-catalog.json'),
            $this->createSalesChannelContext($currentDomain->getId()),
            $this->createSalesChannel(
                Defaults::SALES_CHANNEL_TYPE_API,
                new SalesChannelDomainCollection([$fallbackDomain, $currentDomain])
            )
        );
        $extension->result = [];

        $subscriber->addStoreApiMcpContext($extension);

        static::assertSame([
            'salesChannelFileContext' => [
                'appUrl' => 'https://shopware.example.com',
                'baseUrl' => 'https://headless.example.com/en',
                'publisher' => 'headless.example.com',
                'storeApiMcpServerUrl' => 'https://shopware.example.com/store-api/_mcp',
            ],
        ], $extension->result);
    }

    public function testDomainMatchingTheContextLanguageIsUsedWithoutDomainInTheRequest(): void
    {
        $englishDomain = $this->createDomain('https://en.headless.example.com', Uuid::randomHex());
        $germanDomain = $this->createDomain('https://de.headless.example.com', Uuid::randomHex());

        $extension = new SalesChannelFileRenderParametersExtension(
            $this->createSalesChannelFile('.well-known/ai-catalog.json'),
            $this->createSalesChannelContext(null, $englishDomain->getLanguageId()),
            $this->createSalesChannel(
                Defaults::SALES_CHANNEL_TYPE_STOREFRONT,
                new SalesChannelDomainCollection([$germanDomain, $englishDomain])
            )
        );
        $extension->result = [];

        (new SalesChannelFileStoreApiMcpSubscriber($this->createUrlGeneratorStub(), self::APP_URL, self::switchedOn()))->addStoreApiMcpContext($extension);

        static::assertSame([
            'salesChannelFileContext' => [
                'appUrl' => 'https://shopware.example.com',
                'baseUrl' => 'https://en.headless.example.com',
                'publisher' => 'en.headless.example.com',
                'storeApiMcpServerUrl' => 'https://shopware.example.com/store-api/_mcp',
            ],
        ], $extension->result);
    }

    public function testFirstDomainIsUsedWithoutDomainMatchingTheContextLanguage(): void
    {
        $firstDomain = $this->createDomain('https://first.example.com', Uuid::randomHex());
        $secondDomain = $this->createDomain('https://second.example.com', Uuid::randomHex());

        $extension = new SalesChannelFileRenderParametersExtension(
            $this->createSalesChannelFile('llms.txt'),
            $this->createSalesChannelContext(null, Uuid::randomHex()),
            $this->createSalesChannel(
                Defaults::SALES_CHANNEL_TYPE_STOREFRONT,
                new SalesChannelDomainCollection([$firstDomain, $secondDomain])
            )
        );
        $extension->result = [];

        (new SalesChannelFileStoreApiMcpSubscriber($this->createUrlGeneratorStub(), self::APP_URL, self::switchedOn()))->addStoreApiMcpContext($extension);

        static::assertSame([
            'salesChannelFileContext' => [
                'appUrl' => 'https://shopware.example.com',
                'baseUrl' => 'https://first.example.com',
                'publisher' => 'first.example.com',
                'storeApiMcpServerUrl' => 'https://shopware.example.com/store-api/_mcp',
            ],
        ], $extension->result);
    }

    public function testStoreApiMcpUrlIsAddedForSalesChannelWithoutDomains(): void
    {
        $urlGenerator = $this->createUrlGeneratorStub();

        $extension = new SalesChannelFileRenderParametersExtension(
            $this->createSalesChannelFile('.well-known/ai-catalog.json'),
            $this->createSalesChannelContext(null),
            $this->createSalesChannel(Defaults::SALES_CHANNEL_TYPE_API, new SalesChannelDomainCollection())
        );
        $extension->result = [];

        (new SalesChannelFileStoreApiMcpSubscriber($urlGenerator, self::APP_URL, self::switchedOn()))->addStoreApiMcpContext($extension);

        static::assertSame([
            'salesChannelFileContext' => [
                'appUrl' => 'https://shopware.example.com',
                'storeApiMcpServerUrl' => 'https://shopware.example.com/store-api/_mcp',
            ],
        ], $extension->result);
    }

    public function testStoreApiMcpUrlIsNotAddedWhenTheEndpointIsSwitchedOffForTheSalesChannel(): void
    {
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator
            ->expects($this->never())
            ->method('generate');

        $extension = new SalesChannelFileRenderParametersExtension(
            $this->createSalesChannelFile('.well-known/ai-catalog.json'),
            $this->createSalesChannelContext(null),
            $this->createSalesChannel(Defaults::SALES_CHANNEL_TYPE_API, new SalesChannelDomainCollection())
        );
        $extension->result = [];

        $systemConfigService = new StaticSystemConfigService([
            StoreApiMcpServerController::CONFIG_KEY_ENABLED => true,
            self::SALES_CHANNEL_ID => [StoreApiMcpServerController::CONFIG_KEY_ENABLED => false],
        ]);

        (new SalesChannelFileStoreApiMcpSubscriber($urlGenerator, self::APP_URL, $systemConfigService))->addStoreApiMcpContext($extension);

        static::assertSame([
            'salesChannelFileContext' => [
                'appUrl' => 'https://shopware.example.com',
            ],
        ], $extension->result);
    }

    public function testSalesChannelFileContextIsNotAddedForOtherFiles(): void
    {
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator
            ->expects($this->never())
            ->method('generate');

        $extension = new SalesChannelFileRenderParametersExtension(
            $this->createSalesChannelFile('AGENTS.md'),
            $this->createSalesChannelContext(null),
            $this->createSalesChannel(
                Defaults::SALES_CHANNEL_TYPE_STOREFRONT,
                new SalesChannelDomainCollection([$this->createDomain('https://storefront.example.com')])
            )
        );
        $extension->result = [];

        (new SalesChannelFileStoreApiMcpSubscriber($urlGenerator, self::APP_URL, self::switchedOn()))->addStoreApiMcpContext($extension);

        static::assertSame([], $extension->result);
    }

    private static function switchedOn(): StaticSystemConfigService
    {
        return new StaticSystemConfigService([self::SALES_CHANNEL_ID => [StoreApiMcpServerController::CONFIG_KEY_ENABLED => true]]);
    }

    private function createUrlGeneratorStub(): UrlGeneratorInterface
    {
        $urlGenerator = static::createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('/store-api/_mcp');

        return $urlGenerator;
    }

    private function createSalesChannelContext(?string $domainId, string $languageId = Defaults::LANGUAGE_SYSTEM): SalesChannelContext
    {
        $context = static::createStub(SalesChannelContext::class);
        $context->method('getDomainId')->willReturn($domainId);
        $context->method('getLanguageId')->willReturn($languageId);

        return $context;
    }

    private function createSalesChannel(string $typeId, SalesChannelDomainCollection $domains): SalesChannelEntity
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(self::SALES_CHANNEL_ID);
        $salesChannel->setTypeId($typeId);
        $salesChannel->setDomains($domains);

        return $salesChannel;
    }

    private function createDomain(string $url, string $languageId = Defaults::LANGUAGE_SYSTEM): SalesChannelDomainEntity
    {
        $domain = new SalesChannelDomainEntity();
        $domain->setId(Uuid::randomHex());
        $domain->setUrl($url);
        $domain->setLanguageId($languageId);

        return $domain;
    }

    private function createSalesChannelFile(string $fileName): SalesChannelFile
    {
        return new SalesChannelFile(
            'agentic',
            $fileName,
            'files/agentic/' . $fileName . '.twig',
            'application/json; charset=utf-8',
            'files/agentic/' . $fileName . '.twig',
            []
        );
    }
}
