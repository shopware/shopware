<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\Api;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Api\ProductNumberFkResolver;
use Shopware\Core\Framework\Api\Sync\FkReference;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ProductNumberFkResolver::class)]
class ProductNumberFkResolverTest extends TestCase
{
    public function testGetName(): void
    {
        static::assertSame('product.number', ProductNumberFkResolver::getName());
    }

    #[DataProvider('provideMatchingNumbers')]
    public function testResolvesMatchingNumber(string $storedNumber, string|int $givenNumber): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn([$storedNumber => 'product-id']);

        $reference = new FkReference('ops/0/productId', 'product_category', 'productId', $givenNumber, false);

        (new ProductNumberFkResolver($connection))->resolve([$reference]);

        static::assertSame('product-id', $reference->resolved);
    }

    /**
     * @return \Generator<string, array{storedNumber: string, givenNumber: string|int}>
     */
    public static function provideMatchingNumbers(): \Generator
    {
        yield 'identical number' => ['storedNumber' => 'SW-ABC1', 'givenNumber' => 'SW-ABC1'];
        yield 'uppercase number is found by its lowercase spelling' => ['storedNumber' => 'SW-ABC1', 'givenNumber' => 'sw-abc1'];
        yield 'lowercase number is found by its uppercase spelling' => ['storedNumber' => 'sw-abc1', 'givenNumber' => 'SW-ABC1'];
        yield 'case of umlauts is ignored' => ['storedNumber' => 'TÜR-1', 'givenNumber' => 'tür-1'];
        yield 'numeric number sent as integer' => ['storedNumber' => '10001', 'givenNumber' => 10001];
    }

    public function testKeepsUnknownNumberUnresolved(): void
    {
        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllKeyValue')->willReturn(['SW-ABC1' => 'product-id']);

        $reference = new FkReference('ops/0/productId', 'product_category', 'productId', 'SW-ABC2', false);

        (new ProductNumberFkResolver($connection))->resolve([$reference]);

        static::assertNull($reference->resolved);
    }

    public function testResolveWithEmptyInputDoesNotQuery(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('fetchAllKeyValue');

        static::assertSame([], (new ProductNumberFkResolver($connection))->resolve([]));
    }
}
