<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Product\DataAbstractionLayer;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Product\DataAbstractionLayer\VariantListingUpdater;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('framework')]
class VariantListingUpdaterTest extends TestCase
{
    use IntegrationTestBehaviour;

    private Connection $connection;

    private VariantListingUpdater $updater;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = static::getContainer()->get(Connection::class);
        $this->updater = new VariantListingUpdater($this->connection);
    }

    /**
     * @param positive-int $batchSize
     */
    #[DataProvider('indexingBatchSizes')]
    public function testBatchUpdateDisplaysStandaloneProductsAndGroupsSimpleVariants(int $batchSize): void
    {
        $version = Uuid::fromHexToBytes(Defaults::LIVE_VERSION);
        $ids = [];
        $expected = [];
        for ($index = 0; $index < 501; ++$index) {
            $standalone = Uuid::randomHex();
            $parent = Uuid::randomHex();
            $variant = Uuid::randomHex();
            $ids[] = $standalone;
            $ids[] = $parent;
            foreach ([$standalone, $parent, $variant] as $id) {
                $this->connection->insert('product', [
                    'id' => Uuid::fromHexToBytes($id),
                    'version_id' => $version,
                    'product_number' => $id,
                    'stock' => 1,
                    'parent_id' => $id === $variant ? Uuid::fromHexToBytes($parent) : null,
                    'parent_version_id' => $id === $variant ? $version : null,
                    'display_group' => 'stale',
                ]);
            }
            $expected[$standalone] = hash('sha256', strtoupper($standalone));
            $expected[$parent] = null;
            $expected[$variant] = hash('sha256', strtoupper($parent));
        }

        (new VariantListingUpdater($this->connection, $batchSize))->update($ids, Context::createDefaultContext());

        $actual = $this->connection->fetchAllKeyValue(
            'SELECT LOWER(HEX(id)), display_group FROM product WHERE id IN (:ids) AND version_id = :version',
            ['ids' => Uuid::fromHexToBytesList(array_keys($expected)), 'version' => $version],
            ['ids' => ArrayParameterType::BINARY]
        );
        ksort($expected);
        ksort($actual);
        static::assertSame($expected, $actual);

        $keys = $this->connection->fetchAllKeyValue(
            'SELECT LOWER(HEX(id)), LOWER(HEX(display_group_key)) FROM product WHERE id IN (:ids) AND version_id = :version',
            ['ids' => Uuid::fromHexToBytesList(array_keys($expected)), 'version' => $version],
            ['ids' => ArrayParameterType::BINARY]
        );
        ksort($keys);
        static::assertSame($expected, $keys);
    }

    /**
     * @return \Generator<string, array{positive-int}>
     */
    public static function indexingBatchSizes(): \Generator
    {
        yield 'default entity batch' => [500];
        yield 'configured entity batch' => [37];
    }

    public function testUpdateAppliesSha256DisplayGroupForListingGroupConfiguration(): void
    {
        $liveVersion = Uuid::fromHexToBytes(Defaults::LIVE_VERSION);
        $languageId = Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM);
        $createdAt = '2000-01-01 00:00:00.000';

        $groupHex = Uuid::randomHex();
        $groupBytes = Uuid::fromHexToBytes($groupHex);
        $optionRedHex = Uuid::randomHex();
        $optionGreenHex = Uuid::randomHex();
        $optionRedBytes = Uuid::fromHexToBytes($optionRedHex);
        $optionGreenBytes = Uuid::fromHexToBytes($optionGreenHex);

        $parentId = Uuid::randomBytes();
        $variantAId = Uuid::randomBytes();
        $variantBId = Uuid::randomBytes();

        $parentHex = strtolower(bin2hex($parentId));

        $this->cleanupVariantListingFixture(
            [$variantAId, $variantBId, $parentId],
            [$optionRedBytes, $optionGreenBytes],
            $groupBytes
        );

        $this->connection->insert('property_group', [
            'id' => $groupBytes,
            'created_at' => $createdAt,
        ]);
        $this->connection->insert('property_group_translation', [
            'property_group_id' => $groupBytes,
            'language_id' => $languageId,
            'name' => 'Color',
            'created_at' => $createdAt,
        ]);
        foreach ([[$optionRedBytes, 'Red'], [$optionGreenBytes, 'Green']] as [$optionBytes, $name]) {
            $this->connection->insert('property_group_option', [
                'id' => $optionBytes,
                'property_group_id' => $groupBytes,
                'created_at' => $createdAt,
            ]);
            $this->connection->insert('property_group_option_translation', [
                'property_group_option_id' => $optionBytes,
                'language_id' => $languageId,
                'name' => $name,
                'created_at' => $createdAt,
            ]);
        }

        $listingConfig = json_encode([
            'displayParent' => null,
            'mainVariantId' => null,
            'configuratorGroupConfig' => [[
                'id' => $groupHex,
                'expressionForListings' => true,
                'representation' => 'box',
            ]],
        ], \JSON_THROW_ON_ERROR);

        $this->connection->insert('product', [
            'id' => $parentId,
            'version_id' => $liveVersion,
            'parent_id' => null,
            'parent_version_id' => null,
            'product_number' => 'vl-updater-parent',
            'stock' => 10,
            'variant_listing_config' => $listingConfig,
            'display_group' => null,
        ]);
        foreach ([[$variantAId, 'vl-updater-a'], [$variantBId, 'vl-updater-b']] as [$variantId, $number]) {
            $this->connection->insert('product', [
                'id' => $variantId,
                'version_id' => $liveVersion,
                'parent_id' => $parentId,
                'parent_version_id' => $liveVersion,
                'product_number' => $number,
                'stock' => 10,
                'display_group' => null,
            ]);
        }

        $this->connection->insert('product_option', [
            'product_id' => $variantAId,
            'product_version_id' => $liveVersion,
            'property_group_option_id' => $optionRedBytes,
        ]);
        $this->connection->insert('product_option', [
            'product_id' => $variantBId,
            'product_version_id' => $liveVersion,
            'property_group_option_id' => $optionGreenBytes,
        ]);

        $this->updater->update([$parentHex], Context::createDefaultContext());

        $rows = $this->connection->fetchAllAssociative(
            'SELECT product_number, display_group FROM product WHERE id IN (:ids) AND version_id = :version ORDER BY product_number ASC',
            ['ids' => [$variantAId, $variantBId], 'version' => $liveVersion],
            ['ids' => ArrayParameterType::BINARY]
        );
        $displayByNumber = array_column($rows, 'display_group', 'product_number');

        $expectedRed = hash('sha256', $parentHex . strtolower(bin2hex($optionRedBytes)));
        $expectedGreen = hash('sha256', $parentHex . strtolower(bin2hex($optionGreenBytes)));

        static::assertSame($expectedRed, $displayByNumber['vl-updater-a']);
        static::assertSame($expectedGreen, $displayByNumber['vl-updater-b']);

        $draftVersionId = Uuid::randomHex();
        $draftVersionBytes = Uuid::fromHexToBytes($draftVersionId);

        $this->connection->executeStatement(
            'INSERT INTO product (id, version_id, parent_id, parent_version_id, product_number, stock, variant_listing_config, display_group)
                SELECT id, :draftVersion, parent_id, IF(parent_id IS NULL, NULL, :draftVersion), product_number, stock, variant_listing_config, display_group
                FROM product
                WHERE id = :parentId AND version_id = :liveVersion',
            [
                'parentId' => $parentId,
                'draftVersion' => $draftVersionBytes,
                'liveVersion' => $liveVersion,
            ]
        );
        $this->connection->executeStatement(
            'INSERT INTO product (id, version_id, parent_id, parent_version_id, product_number, stock, variant_listing_config, display_group)
                SELECT id, :draftVersion, parent_id, :draftVersion, product_number, stock, variant_listing_config, display_group
                FROM product
                WHERE id IN (:ids) AND version_id = :liveVersion',
            [
                'ids' => [$variantAId, $variantBId],
                'draftVersion' => $draftVersionBytes,
                'liveVersion' => $liveVersion,
            ],
            ['ids' => ArrayParameterType::BINARY]
        );
        $this->connection->insert('product_option', [
            'product_id' => $variantAId,
            'product_version_id' => $draftVersionBytes,
            'property_group_option_id' => $optionGreenBytes,
        ]);
        $this->connection->insert('product_option', [
            'product_id' => $variantBId,
            'product_version_id' => $draftVersionBytes,
            'property_group_option_id' => $optionRedBytes,
        ]);

        $this->updater->update([$parentHex], Context::createDefaultContext()->createWithVersionId($draftVersionId));

        $draftDisplayByNumber = $this->connection->fetchAllKeyValue(
            'SELECT product_number, display_group FROM product WHERE id IN (:ids) AND version_id = :version ORDER BY product_number ASC',
            ['ids' => [$variantAId, $variantBId], 'version' => $draftVersionBytes],
            ['ids' => ArrayParameterType::BINARY]
        );

        static::assertSame($expectedGreen, $draftDisplayByNumber['vl-updater-a']);
        static::assertSame($expectedRed, $draftDisplayByNumber['vl-updater-b']);

        $this->cleanupVariantListingFixture(
            [$variantAId, $variantBId, $parentId],
            [$optionRedBytes, $optionGreenBytes],
            $groupBytes
        );
    }

    public function testUpdateRepairsSingleVariantWhoseDisplayGroupWasLost(): void
    {
        $liveVersion = Uuid::fromHexToBytes(Defaults::LIVE_VERSION);

        $parentId = Uuid::randomBytes();
        $parentHex = strtolower(bin2hex($parentId));
        $expected = hash('sha256', strtoupper($parentHex));

        $variantIds = [Uuid::randomBytes(), Uuid::randomBytes(), Uuid::randomBytes()];

        // no configuratorGroupConfig, so all variants share the parent based display group
        $this->connection->insert('product', [
            'id' => $parentId,
            'version_id' => $liveVersion,
            'product_number' => 'vl-repair-parent',
            'stock' => 10,
            'variant_listing_config' => json_encode([
                'displayParent' => null,
                'mainVariantId' => null,
                'configuratorGroupConfig' => [],
            ], \JSON_THROW_ON_ERROR),
            'display_group' => null,
        ]);

        foreach ($variantIds as $index => $variantId) {
            $this->connection->insert('product', [
                'id' => $variantId,
                'version_id' => $liveVersion,
                'parent_id' => $parentId,
                'parent_version_id' => $liveVersion,
                'product_number' => 'vl-repair-variant-' . $index,
                'stock' => 10,
                'display_group' => null,
            ]);
        }

        $this->updater->update([$parentHex], Context::createDefaultContext());

        // one variant loses its display group, e.g. because it was created after the last indexing run
        $brokenId = $variantIds[0];
        $this->connection->executeStatement(
            'UPDATE product SET display_group = NULL WHERE id = :id AND version_id = :version',
            ['id' => $brokenId, 'version' => $liveVersion]
        );

        $this->updater->update([$parentHex], Context::createDefaultContext());

        $displayGroups = $this->connection->fetchAllKeyValue(
            'SELECT product_number, display_group FROM product WHERE id IN (:ids) AND version_id = :version',
            ['ids' => $variantIds, 'version' => $liveVersion],
            ['ids' => ArrayParameterType::BINARY]
        );

        static::assertSame(
            ['vl-repair-variant-0' => $expected, 'vl-repair-variant-1' => $expected, 'vl-repair-variant-2' => $expected],
            $displayGroups
        );

        $this->connection->executeStatement(
            'DELETE FROM product WHERE id IN (:ids)',
            ['ids' => [...$variantIds, $parentId]],
            ['ids' => ArrayParameterType::BINARY]
        );
    }

    /**
     * @param list<string> $productIds
     * @param list<string> $optionIds
     */
    private function cleanupVariantListingFixture(
        array $productIds,
        array $optionIds,
        string $groupBytes
    ): void {
        $this->connection->executeStatement(
            'DELETE FROM product_option WHERE property_group_option_id IN (:ids)',
            ['ids' => $optionIds],
            ['ids' => ArrayParameterType::BINARY]
        );
        foreach ($productIds as $id) {
            $this->connection->executeStatement('DELETE FROM product WHERE id = :id', ['id' => $id]);
        }
        foreach ($optionIds as $optionId) {
            $this->connection->executeStatement(
                'DELETE FROM property_group_option_translation WHERE property_group_option_id = :id',
                ['id' => $optionId]
            );
            $this->connection->executeStatement(
                'DELETE FROM property_group_option WHERE id = :id',
                ['id' => $optionId]
            );
        }
        $this->connection->executeStatement(
            'DELETE FROM property_group_translation WHERE property_group_id = :id',
            ['id' => $groupBytes]
        );
        $this->connection->executeStatement(
            'DELETE FROM property_group WHERE id = :id',
            ['id' => $groupBytes]
        );
    }
}
