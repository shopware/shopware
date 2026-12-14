<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp\Write;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\Aggregate\ProductCategory\ProductCategoryDefinition;
use Shopware\Core\Content\Product\Aggregate\ProductTranslation\ProductTranslationDefinition;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Write\McpRecordExistence;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
class McpRecordExistenceTest extends TestCase
{
    use IntegrationTestBehaviour;

    private McpRecordExistence $existence;

    private Context $context;

    protected function setUp(): void
    {
        $this->existence = new McpRecordExistence(static::getContainer()->get(Connection::class));
        $this->context = Context::createDefaultContext();
    }

    public function testARecordIsLookedUpInExactlyTheVersionItIsWrittenTo(): void
    {
        $versioned = $this->createProduct();
        $liveOnly = $this->createProduct();
        $versionId = static::getContainer()->get('product.repository')->createVersion($versioned, $this->context);

        $records = [
            'versioned live' => ['id' => $versioned],
            'versioned draft' => ['id' => $versioned, 'versionId' => $versionId],
            'live only, in the draft' => ['id' => $liveOnly, 'versionId' => $versionId],
            'live only' => ['id' => $liveOnly],
            'new' => ['id' => Uuid::randomHex()],
        ];

        static::assertSame(
            ['versioned live' => true, 'versioned draft' => true, 'live only, in the draft' => false, 'live only' => true, 'new' => false],
            $this->exist($this->definition(ProductDefinition::class), $records, Defaults::LIVE_VERSION),
        );

        // A record without a versionId is written to the version of the context.
        static::assertSame(
            [true, false],
            $this->exist($this->definition(ProductDefinition::class), [['id' => $versioned], ['id' => $liveOnly]], $versionId),
        );
    }

    public function testARecordWithoutAnIdIsLookedUpByItsKeyFields(): void
    {
        $productId = $this->createProduct();
        $versionId = static::getContainer()->get('product.repository')->createVersion($productId, $this->context);

        static::assertSame(
            [true, false, true, false],
            $this->exist($this->definition(ProductTranslationDefinition::class), [
                ['productId' => $productId, 'languageId' => Defaults::LANGUAGE_SYSTEM],
                ['productId' => $productId, 'languageId' => Uuid::randomHex()],
                ['productId' => $productId, 'languageId' => Defaults::LANGUAGE_SYSTEM, 'productVersionId' => $versionId],
                ['productId' => Uuid::randomHex(), 'languageId' => Defaults::LANGUAGE_SYSTEM, 'productVersionId' => $versionId],
            ], $versionId),
        );
    }

    public function testAMappingRowIsLookedUpByItsKeyFields(): void
    {
        $categoryId = static::getContainer()->get('category.repository')->searchIds((new Criteria())->setLimit(1), $this->context)->firstId();
        static::assertIsString($categoryId);
        $productId = $this->createProduct(['categories' => [['id' => $categoryId]]]);

        static::assertSame(
            [true, false],
            $this->exist($this->definition(ProductCategoryDefinition::class), [
                ['productId' => $productId, 'categoryId' => $categoryId],
                ['productId' => $productId, 'categoryId' => Uuid::randomHex()],
            ], Defaults::LIVE_VERSION),
        );
    }

    /**
     * @param array<array-key, array<string, mixed>> $records
     *
     * @return array<array-key, bool>
     */
    private function exist(EntityDefinition $definition, array $records, string $versionId): array
    {
        $keys = $this->existence->keys($definition, $records, $versionId);
        $resolved = array_filter($keys);
        static::assertCount(\count($records), $resolved);

        return $this->existence->exist($definition, $resolved);
    }

    /**
     * @param class-string<EntityDefinition> $class
     */
    private function definition(string $class): EntityDefinition
    {
        return static::getContainer()->get(DefinitionInstanceRegistry::class)->get($class);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function createProduct(array $extra = []): string
    {
        $id = Uuid::randomHex();

        static::getContainer()->get('product.repository')->create([[
            'id' => $id,
            'productNumber' => Uuid::randomHex(),
            'stock' => 1,
            'name' => 'Record existence',
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10, 'net' => 10, 'linked' => false]],
            'tax' => ['name' => 'test', 'taxRate' => 19],
            ...$extra,
        ]], $this->context);

        return $id;
    }
}
