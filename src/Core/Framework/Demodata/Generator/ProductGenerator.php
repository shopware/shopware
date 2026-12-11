<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Demodata\Generator;

use Doctrine\DBAL\Connection;
use Faker\Generator;
use Shopware\Core\Content\Product\Aggregate\ProductVisibility\ProductVisibilityDefinition;
use Shopware\Core\Content\Product\DataAbstractionLayer\StatesUpdater;
use Shopware\Core\Content\Product\ProductDefinition;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Doctrine\RetryableTransaction;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexerRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\InheritanceUpdater;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Demodata\DemodataContext;
use Shopware\Core\Framework\Demodata\DemodataException;
use Shopware\Core\Framework\Demodata\DemodataGeneratorInterface;
use Shopware\Core\Framework\Demodata\DemodataService;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Random;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Tax\TaxCollection;
use Shopware\Core\System\Tax\TaxEntity;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal
 */
#[Package('inventory')]
class ProductGenerator implements DemodataGeneratorInterface
{
    private SymfonyStyle $io;

    private Generator $faker;

    /**
     * @var \SplMinHeap<array{int, string}>
     */
    private \SplMinHeap $categoryUsage;

    /**
     * @internal
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly DefinitionInstanceRegistry $registry,
        private readonly InheritanceUpdater $updater,
        private readonly ?StatesUpdater $statesUpdater = null,
        private readonly ?ProductDocumentFileProvider $documentFileProvider = null,
    ) {
    }

    public function getDefinition(): string
    {
        return ProductDefinition::class;
    }

    /**
     * @param mixed[] $options
     */
    public function generate(int $numberOfItems, DemodataContext $context, array $options = []): void
    {
        $this->faker = $context->getFaker();
        $this->io = $context->getConsole();

        $this->createProducts($context->getContext(), $numberOfItems, $this->documentFileProvider?->getDocuments($context) ?? []);
    }

    /**
     * @param list<array{title: string, mediaId: string}> $documents
     */
    private function createProducts(Context $context, int $count, array $documents): void
    {
        $visibilities = $this->buildVisibilities();

        $taxes = $this->getTaxes($context);

        if ($taxes->count() === 0) {
            throw DemodataException::wrongExecutionOrder();
        }

        $properties = $this->getProperties();
        $propertyOptionIds = array_merge(...array_values($properties));

        $this->categoryUsage = $this->getCategoryUsage();

        $this->io->progressStart($count);

        $mediaIds = $this->getMediaIds();
        $downloadMediaIds = $this->getMediaIds('product_download');

        $ruleIds = $this->getIds('rule');

        $manufacturers = $this->getIds('product_manufacturer');

        $tags = $this->getIds('tag');

        $instantDeliveryId = $this->getInstantDeliveryId();

        $combinations = [];
        for ($i = 0; $i <= 20; ++$i) {
            $combinations[] = $this->buildCombinations($properties);
        }

        $max = max(min($count / 3, 200), 5);
        $prices = [];
        for ($i = 0; $i <= $max; ++$i) {
            $prices[] = $this->createPrices($ruleIds);
        }

        $payload = [];
        for ($i = 0; $i < $count; ++$i) {
            $product = $this->createSimpleProduct($taxes, $manufacturers, $tags);

            $product['prices'] = $this->faker->randomElement($prices);

            $product['visibilities'] = $visibilities;

            if ($mediaIds) {
                $product['cover'] = ['mediaId' => Random::getRandomArrayElement($mediaIds)];

                $product['media'] = array_map(static fn (string $id): array => ['mediaId' => $id], $this->faker->randomElements($mediaIds, min(\count($mediaIds), random_int(2, 5))));
            }

            $product['properties'] = $this->buildProperties($propertyOptionIds);

            if ($documents !== []) {
                $product['documents'] = $this->buildDocuments($documents);
            }

            if ($i % 40 === 0) {
                $combination = $this->faker->randomElement($combinations);
                $product = [...$product, ...$this->buildVariants($combination, $prices, $taxes)];
            } elseif ($i % 20 === 0 && $downloadMediaIds !== []) {
                $product = [...$product, ...$this->buildDownloads($downloadMediaIds, $instantDeliveryId)];
            }

            $payload[] = $product;

            if (\count($payload) >= 100) {
                $this->io->progressAdvance(\count($payload));
                $this->write($payload, $context);
                $payload = [];
            }
        }

        if ($payload !== []) {
            $this->write($payload, $context);
        }

        $this->io->progressFinish();
    }

    /**
     * @param array<string, list<string>> $properties
     *
     * @return array<array<string, mixed>>
     */
    private function buildCombinations(array $properties): array
    {
        $propertyCount = \count($properties);
        $selectedCount = $propertyCount === 0 ? 0 : random_int(1, min($propertyCount, 4));
        $properties = $this->faker->randomElements($properties, $selectedCount);

        $mapped = [];
        // reduce permutation count
        foreach ($properties as $index => $values) {
            $permutations = is_countable($values) ? \count($values) : 0;
            if ($permutations > 4) {
                $permutations = random_int(2, 4);
            }
            $mapped[$index] = $this->faker->randomElements($values, $permutations);
        }
        $properties = $mapped;

        $result = [[]];
        foreach ($properties as $property => $property_values) {
            $tmp = [];
            foreach ($result as $result_item) {
                foreach ($property_values as $property_value) {
                    $tmp[] = array_merge($result_item, [$property => $property_value]);
                }
            }
            $result = $tmp;
        }

        return $result;
    }

    /**
     * @param list<array<string, mixed>> $combinations
     * @param list<list<array<string, mixed>>> $prices
     *
     * @return array<string, mixed>
     */
    private function buildVariants(array $combinations, array $prices, TaxCollection $taxes): array
    {
        $configurator = [];

        $variants = [];
        foreach ($combinations as $options) {
            $price = $this->faker->randomFloat(2, 1, 1000);
            $tax = $this->getRandomTax($taxes);
            $taxRate = 1 + ($tax->getTaxRate() / 100);

            $id = Uuid::randomHex();
            $variants[] = [
                'id' => $id,
                'productNumber' => 'SW_' . $id,
                'type' => ProductDefinition::TYPE_PHYSICAL,
                'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => $price, 'net' => $price / $taxRate, 'linked' => true]],
                'active' => true,
                'stock' => $this->faker->numberBetween(1, 50),
                'prices' => $this->faker->randomElement($prices),
                'options' => array_map(static fn ($id): array => ['id' => $id], $options),
            ];

            $configurator = [...$configurator, ...array_values($options)];
        }

        return [
            'children' => $variants,
            'configuratorSettings' => array_map(static fn (string $id): array => ['optionId' => $id], array_filter(array_unique($configurator))),
        ];
    }

    /**
     * @param list<string>|list<array<string, string>> $downloadMediaIds
     *
     * @return array{downloads: list<array{id: string, mediaId: string, position: int}>, type: ProductDefinition::TYPE_DIGITAL, maxPurchase: 1, deliveryTimeId: string|null}
     */
    private function buildDownloads(array $downloadMediaIds, ?string $instantDeliveryId): array
    {
        $mediaIds = $this->faker->randomElements($downloadMediaIds, min(\count($downloadMediaIds), random_int(1, 3)), false);

        $downloads = [];
        foreach ($mediaIds as $position => $mediaId) {
            $downloads[] = [
                'id' => Uuid::randomHex(),
                'mediaId' => $mediaId,
                'position' => $position,
            ];
        }

        return [
            'downloads' => $downloads,
            'type' => ProductDefinition::TYPE_DIGITAL,
            'maxPurchase' => 1,
            'deliveryTimeId' => $instantDeliveryId,
        ];
    }

    /**
     * @param list<array{title: string, mediaId: string}> $documents
     *
     * @return list<array{id: string, position: int, title: string, mediaId: string, customFields: array<string, bool>}>
     */
    private function buildDocuments(array $documents): array
    {
        $payload = [];
        foreach ($this->faker->randomElements($documents, $this->faker->numberBetween(0, \count($documents))) as $position => $document) {
            $payload[] = [
                'id' => Uuid::randomHex(),
                'position' => $position,
                'title' => $document['title'],
                'mediaId' => $document['mediaId'],
                'customFields' => [DemodataService::DEMODATA_CUSTOM_FIELDS_KEY => true],
            ];
        }

        return $payload;
    }

    /**
     * @param list<array<string, mixed>> $payload
     */
    private function write(array $payload, Context $context): void
    {
        $context->addState(EntityIndexerRegistry::DISABLE_INDEXING);

        $this->registry->getRepository('product')->create($payload, $context);

        $all = array_column($payload, 'id');
        foreach ($payload as $product) {
            if (!isset($product['children'])) {
                continue;
            }
            $all = [...$all, ...array_column($product['children'], 'id')];
        }

        RetryableTransaction::retryable($this->connection, function () use ($all, $context): void {
            $this->updater->update(ProductDefinition::ENTITY_NAME, $all, $context);

            if (!Feature::isActive('v6.8.0.0')) {
                Feature::silent('v6.8.0.0', function () use ($all, $context): void {
                    $this->statesUpdater?->update($all, $context);
                });
            }
        });

        $context->removeState(EntityIndexerRegistry::DISABLE_INDEXING);
    }

    private function getTaxes(Context $context): TaxCollection
    {
        $taxRepository = $this->registry->getRepository('tax');

        $taxCollection = $taxRepository->search(new Criteria(), $context)->getEntities();
        \assert($taxCollection instanceof TaxCollection);

        return $taxCollection;
    }

    /**
     * @param array<string> $manufacturer
     * @param array<string> $tags
     *
     * @return array<string, mixed>
     */
    private function createSimpleProduct(
        TaxCollection $taxes,
        array $manufacturer,
        array $tags
    ): array {
        $price = $this->faker->randomFloat(2, 1, 1000);
        $purchasePrice = $this->faker->randomFloat(2, 1, 1000);
        $tax = $this->getRandomTax($taxes);
        $taxRate = 1 + ($tax->getTaxRate() / 100);

        return [
            'id' => Uuid::randomHex(),
            'type' => ProductDefinition::TYPE_PHYSICAL,
            'productNumber' => 'SW_' . Uuid::randomHex(),
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => $price, 'net' => $price / $taxRate, 'linked' => true]],
            'purchasePrices' => [['currencyId' => Defaults::CURRENCY, 'gross' => $purchasePrice, 'net' => $purchasePrice / $taxRate, 'linked' => true]],
            'name' => $this->faker->format('productName'),
            'description' => $this->faker->text(),
            'taxId' => $tax->getId(),
            'manufacturerId' => $this->faker->randomElement($manufacturer),
            'active' => true,
            'height' => $this->faker->numberBetween(1, 1000),
            'width' => $this->faker->numberBetween(1, 1000),
            'categories' => $this->getCategoryIds(),
            'tags' => $this->getTags($tags),
            'stock' => $this->faker->numberBetween(1, 50),
            'customFields' => [DemodataService::DEMODATA_CUSTOM_FIELDS_KEY => true],
        ];
    }

    /**
     * @param array<string> $rules
     *
     * @return list<array<string, mixed>>
     */
    private function createPrices(array $rules): array
    {
        $prices = [];
        $rules = \array_slice(
            $rules,
            random_int(0, \max(\count($rules) - 3, 1)),
            random_int(1, 3)
        );

        $values = [];
        for ($i = 1; $i <= 200; ++$i) {
            $value = $this->faker->randomFloat(2, $i * 10, $i * 100);

            $values[] = [
                $value,
                round($value / 100 * random_int(50, 90), 2),
            ];
        }

        foreach ($rules as $ruleId) {
            $price = $this->faker->randomElement($values);

            $prices[] = [
                'ruleId' => $ruleId,
                'quantityStart' => 1,
                'quantityEnd' => 10,
                'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => $price[0], 'net' => $price[0] / 119, 'linked' => false]],
            ];

            $prices[] = [
                'ruleId' => $ruleId,
                'quantityStart' => 11,
                'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => $price[1], 'net' => $price[1] / 119, 'linked' => false]],
            ];
        }

        return $prices;
    }

    /**
     * @param array<string> $tags
     *
     * @return array<array{id: string}>
     */
    private function getTags(array $tags): array
    {
        $tagAssignments = [];

        if ($tags !== []) {
            $chosenTags = $this->faker->randomElements($tags, $this->faker->randomDigit(), false);

            if ($chosenTags !== []) {
                $tagAssignments = array_map(
                    static fn ($id): array => ['id' => $id],
                    $chosenTags
                );
            }
        }

        return $tagAssignments;
    }

    /**
     * @return array<string, list<string>>
     */
    private function getProperties(): array
    {
        $options = $this->connection->fetchAllAssociative('SELECT LOWER(HEX(id)) as id, LOWER(HEX(property_group_id)) as property_group_id FROM property_group_option');

        $grouped = [];
        foreach ($options as $option) {
            $grouped[(string) $option['property_group_id']][] = (string) $option['id'];
        }

        return $grouped;
    }

    /**
     * @return array<array{salesChannelId: string, visibility: ProductVisibilityDefinition::VISIBILITY_ALL}>
     */
    private function buildVisibilities(): array
    {
        $ids = $this->connection->fetchAllAssociative('SELECT LOWER(HEX(id)) as id FROM sales_channel LIMIT 100');

        return array_map(static fn (array $id): array => ['salesChannelId' => $id['id'], 'visibility' => ProductVisibilityDefinition::VISIBILITY_ALL], $ids);
    }

    /**
     * @return list<string>
     */
    private function getMediaIds(string $entity = 'product'): array
    {
        $repository = $this->registry->getRepository('media');

        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('mediaFolder.defaultFolder.entity', $entity));
        $criteria->setLimit(500);

        return $repository->searchIds($criteria, Context::createDefaultContext())->getIds();
    }

    /**
     * @return list<string>
     */
    private function getIds(string $table): array
    {
        return $this->connection->fetchFirstColumn('SELECT LOWER(HEX(id)) as id FROM ' . $table . ' LIMIT 500');
    }

    /**
     * @return \SplMinHeap<array{int, string}>
     */
    private function getCategoryUsage(): \SplMinHeap
    {
        $usage = $this->connection->fetchAllKeyValue('
            SELECT LOWER(HEX(category.id)) as id, COUNT(pc.product_id) as product_count
            FROM category
             LEFT JOIN product_category pc
               ON pc.category_id = category.id
            WHERE category.child_count = 0
            GROUP BY category.id');

        /** @var \SplMinHeap<array{int, string}> $heap */
        $heap = new \SplMinHeap();
        foreach ($usage as $id => $productCount) {
            $heap->insert([(int) $productCount, (string) $id]);
        }

        return $heap;
    }

    /**
     * @return list<array{id: string}>
     */
    private function getCategoryIds(): array
    {
        $leastUsed = [];
        $count = min($this->categoryUsage->count(), $this->faker->numberBetween(1, 3));
        for ($i = 0; $i < $count; ++$i) {
            $leastUsed[] = $this->categoryUsage->extract();
        }

        foreach ($leastUsed as [$productCount, $id]) {
            $this->categoryUsage->insert([$productCount + 1, $id]);
        }

        return array_map(static fn (array $category): array => ['id' => $category[1]], $leastUsed);
    }

    /**
     * @param list<string> $optionIds
     *
     * @return list<array{id: string}>
     */
    private function buildProperties(array $optionIds): array
    {
        $count = min(\count($optionIds), random_int(4, 10));

        $picked = [];
        while (\count($picked) < $count) {
            $id = $optionIds[random_int(0, \count($optionIds) - 1)];
            $picked[$id] = ['id' => $id];
        }

        return array_values($picked);
    }

    private function getInstantDeliveryId(): ?string
    {
        $id = $this->connection->fetchOne('SELECT LOWER(HEX(delivery_time_id)) FROM delivery_time_translation WHERE `name` = "Instant download" LIMIT 1');

        return \is_string($id) ? $id : null;
    }

    private function getRandomTax(TaxCollection $taxes): TaxEntity
    {
        $taxIds = $taxes->getIds();
        if ($taxIds === []) {
            throw DemodataException::wrongExecutionOrder();
        }

        $tax = $taxes->get((string) array_rand($taxIds));
        if (!$tax instanceof TaxEntity) {
            throw DemodataException::wrongExecutionOrder();
        }

        return $tax;
    }
}
