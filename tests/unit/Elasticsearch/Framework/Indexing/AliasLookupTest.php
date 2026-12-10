<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Elasticsearch\Framework\Indexing;

use OpenSearch\Client;
use OpenSearch\Exception\ForbiddenHttpException;
use OpenSearch\Exception\UnauthorizedHttpException;
use OpenSearch\Namespaces\IndicesNamespace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Elasticsearch\Framework\Indexing\AliasLookup;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(AliasLookup::class)]
class AliasLookupTest extends TestCase
{
    public function testExistsFindsTheAliasOnItsOwnIndices(): void
    {
        $indices = $this->createMock(IndicesNamespace::class);
        $indices->expects($this->once())
            ->method('existsAlias')
            ->with(['index' => 'sw_product_*', 'name' => 'sw_product'])
            ->willReturn(true);

        static::assertTrue(AliasLookup::exists($this->createClient($indices), 'sw_product'));
    }

    #[DataProvider('aliasStateProvider')]
    public function testExistsLooksUpTheAliasOnAllIndicesWhenItsOwnIndicesDoNotHoldIt(bool $exists): void
    {
        $requests = [];
        $indices = $this->createMock(IndicesNamespace::class);
        $indices->expects($this->exactly(2))
            ->method('existsAlias')
            ->willReturnCallback(static function (array $params) use (&$requests, $exists): bool {
                $requests[] = $params;

                return isset($params['index']) ? false : $exists;
            });

        static::assertSame($exists, AliasLookup::exists($this->createClient($indices), 'sw_product'));
        static::assertSame([
            ['index' => 'sw_product_*', 'name' => 'sw_product'],
            ['name' => 'sw_product'],
        ], $requests);
    }

    public function testExistsTreatsAForbiddenLookupOnAllIndicesAsMissing(): void
    {
        $indices = $this->createMock(IndicesNamespace::class);
        $indices->expects($this->exactly(2))
            ->method('existsAlias')
            ->willReturnCallback(static function (array $params): bool {
                if (!isset($params['index'])) {
                    throw new ForbiddenHttpException('no permissions for [indices:admin/aliases/get]');
                }

                return false;
            });

        static::assertFalse(AliasLookup::exists($this->createClient($indices), 'sw_product'));
    }

    public function testExistsRethrowsOtherErrors(): void
    {
        $indices = $this->createMock(IndicesNamespace::class);
        $indices->expects($this->exactly(2))
            ->method('existsAlias')
            ->willReturnCallback(static function (array $params): bool {
                if (!isset($params['index'])) {
                    throw new UnauthorizedHttpException('Unauthorized');
                }

                return false;
            });

        $this->expectException(UnauthorizedHttpException::class);

        AliasLookup::exists($this->createClient($indices), 'sw_product');
    }

    public function testGetLooksUpTheAliasOnAllIndices(): void
    {
        $holders = ['restored_sw_product_1' => ['aliases' => ['sw_product' => []]]];

        $indices = $this->createMock(IndicesNamespace::class);
        $indices->expects($this->once())
            ->method('getAlias')
            ->with(['name' => 'sw_product'])
            ->willReturn($holders);

        static::assertSame($holders, AliasLookup::get($this->createClient($indices), 'sw_product'));
    }

    public function testGetLooksUpTheAliasOnItsOwnIndicesWhenForbidden(): void
    {
        $holders = ['sw_product_1' => ['aliases' => ['sw_product' => []]]];

        $requests = [];
        $indices = $this->createMock(IndicesNamespace::class);
        $indices->expects($this->exactly(2))
            ->method('getAlias')
            ->willReturnCallback(static function (array $params) use (&$requests, $holders): array {
                $requests[] = $params;

                if (!isset($params['index'])) {
                    throw new ForbiddenHttpException('no permissions for [indices:admin/aliases/get]');
                }

                return $holders;
            });

        static::assertSame($holders, AliasLookup::get($this->createClient($indices), 'sw_product'));
        static::assertSame([
            ['name' => 'sw_product'],
            ['index' => 'sw_product_*', 'name' => 'sw_product'],
        ], $requests);
    }

    public function testGetRethrowsOtherErrors(): void
    {
        $indices = $this->createMock(IndicesNamespace::class);
        $indices->expects($this->once())
            ->method('getAlias')
            ->willThrowException(new UnauthorizedHttpException('Unauthorized'));

        $this->expectException(UnauthorizedHttpException::class);

        AliasLookup::get($this->createClient($indices), 'sw_product');
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function aliasStateProvider(): iterable
    {
        yield 'alias exists' => [true];
        yield 'alias is missing' => [false];
    }

    private function createClient(IndicesNamespace $indices): Client
    {
        $client = static::createStub(Client::class);
        $client->method('indices')->willReturn($indices);

        return $client;
    }
}
