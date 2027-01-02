<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Resource;

use Mcp\Schema\Content\TextResourceContents;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Resource\CurrencyListResource;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Currency\CurrencyCollection;
use Shopware\Core\System\Currency\CurrencyEntity;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(CurrencyListResource::class)]
class CurrencyListResourceTest extends TestCase
{
    public function testReturnsFormattedCurrencies(): void
    {
        $id = Uuid::randomHex();
        $currency = new CurrencyEntity();
        $currency->setId($id);
        $currency->setIsoCode('EUR');
        $currency->setSymbol('€');
        $currency->setFactor(1.0);
        $currency->setName('Euro');

        $collection = new CurrencyCollection([$currency]);
        $context = Context::createDefaultContext();

        $searchResult = new EntitySearchResult(
            'currency',
            1,
            $collection,
            null,
            new Criteria(),
            $context,
        );

        // The resource must search with the context of the provider, never with a context of its own.
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->once())
            ->method('search')
            ->with(static::isInstanceOf(Criteria::class), static::identicalTo($context))
            ->willReturn($searchResult);

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($context);

        $resource = new CurrencyListResource($repository, $contextProvider);
        $result = ($resource)()->contents[0];
        static::assertInstanceOf(TextResourceContents::class, $result);

        static::assertSame('shopware://currencies', $result->uri);
        static::assertSame('application/json', $result->mimeType);

        $data = json_decode($result->text, true, 512, \JSON_THROW_ON_ERROR);
        static::assertCount(1, $data);
        static::assertSame($id, $data[0]['id']);
        static::assertSame('EUR', $data[0]['isoCode']);
        static::assertSame('€', $data[0]['symbol']);
        static::assertEquals(1.0, $data[0]['factor']);
        static::assertSame('Euro', $data[0]['name']);
    }
}
