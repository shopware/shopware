<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Mapping;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutEntity;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
class DefaultMappingCreationTest extends TestCase
{
    use AdminFunctionalTestBehaviour;
    private const COMPONENT = 'Sw:Product:PriceDisplay';

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('draftCreationPaths')]
    public function testDraftScaffoldsReceiveTheDefaultMapping(string $action, array $payload): void
    {
        $body = $this->mutate($action, ['rootSource' => 'product', ...$payload]);

        $this->assertDefaultMapping($body['layout'][0]);
    }

    public function testPresetInsertionScaffoldsReceiveTheDefaultMapping(): void
    {
        $body = $this->mutate('insert-preset', ['rootSource' => 'product', 'layout' => [], 'presetId' => 'Sw:ProductDetailPage']);

        $this->assertDefaultMapping($this->findElement($body['layout'], self::COMPONENT));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function draftCreationPaths(): iterable
    {
        yield 'fresh insertion' => ['insert-element', ['layout' => [], 'type' => self::COMPONENT]];
        yield 'replacement creates a fresh scaffold' => ['replace-element', [
            'layout' => [['id' => 'old-element', 'component' => 'Sw:Grid:Container']],
            'elementId' => 'old-element',
            'newType' => self::COMPONENT,
        ]];
    }

    public function testPlainDalCreationSeedsStoredDefaults(): void
    {
        $id = Uuid::randomHex();

        $this->repository()->create([$this->layoutPayload($id, [['id' => 'product-price', 'component' => self::COMPONENT]])], Context::createDefaultContext());

        $this->assertStoredDefaults($id);
    }

    public function testLayoutWriteRouteCreationSeedsStoredDefaults(): void
    {
        $id = Uuid::randomHex();
        $payload = $this->layoutPayload($id, [['id' => 'product-price', 'component' => self::COMPONENT]]);
        $fields = array_diff_key($payload, ['id' => true, 'layout' => true, 'rootAssociations' => true]);

        $this->getBrowser()->jsonRequest('POST', '/api/_action/content-system/layout/write', ['rows' => [
            ['id' => $id, 'expectedHeadRevisionId' => null, 'layout' => $payload['layout'], 'rootAssociations' => $payload['rootAssociations'], 'fields' => $fields],
        ]]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $this->assertStoredDefaults($id);
    }

    public function testPersistedInsertionSeedsTheRootMapping(): void
    {
        $id = Uuid::randomHex();
        $this->repository()->create([$this->layoutPayload($id, [['id' => 'container', 'component' => 'Sw:Grid:Container']])], Context::createDefaultContext());

        $this->mutate($id . '/insert-element', ['type' => self::COMPONENT, 'expectedHeadRevisionId' => $this->live($id)]);

        $element = $this->reload($id)->getLayout()[1];
        static::assertSame(['type' => 'root', 'id' => 'product'], $element->contextDefinitions->getAllConsumers()['product']->source?->jsonSerialize());
    }

    public function testPersistedUnmappingKeepsTheManualDataRequirement(): void
    {
        $layout = $this->persistedProductElement(['product' => [
            'type' => 'single', 'required' => false, 'scope' => 'root', 'source' => ['type' => 'root', 'id' => 'product'],
        ]]);

        $this->mutate($layout->getId() . '/unmap-property', ['elementId' => 'product-element', 'propertyKey' => 'product', 'expectedHeadRevisionId' => $this->live($layout->getId())]);

        $element = $this->reload($layout->getId())->getLayout()[0];
        static::assertSame([], $element->contextDefinitions->getAllConsumers());
        static::assertArrayHasKey('product', $element->dataRequirements);
    }

    public function testPlainSaveAndReloadDoesNotReseedADeliberatelyUnmappedElement(): void
    {
        $layout = $this->persistedProductElement([]);
        $requirements = $layout->getLayout()[0]->dataRequirements;

        $this->repository()->update([['id' => $layout->getId(), 'layout' => $layout->getLayout()]], Context::createDefaultContext());

        $saved = $this->reload($layout->getId())->getLayout()[0];
        static::assertSame([], $saved->contextDefinitions->getAllConsumers());
        static::assertEquals($requirements, $saved->dataRequirements);
    }

    /**
     * @param list<string> $unmappedPropertyKeys
     * @param array{type: string, id: string}|null $expectedSource
     */
    #[DataProvider('copiedMappingStates')]
    public function testDuplicationPreservesMappingStateThroughSaveAndReload(array $unmappedPropertyKeys, ?array $expectedSource): void
    {
        $body = $this->mutate('insert-element', ['layout' => [], 'rootSource' => 'product', 'type' => self::COMPONENT]);
        $elementId = $body['layout'][0]['id'];
        foreach ($unmappedPropertyKeys as $propertyKey) {
            $body = $this->mutate('unmap-property', [
                'layout' => $body['layout'],
                'rootSource' => 'product',
                'elementId' => $elementId,
                'propertyKey' => $propertyKey,
            ]);
        }
        $originalConsumers = $body['layout'][0]['acceptsContext'];

        $duplicated = $this->mutate('duplicate-element', [
            'layout' => $body['layout'],
            'rootSource' => 'product',
            'elementId' => $elementId,
        ]);

        static::assertCount(2, $duplicated['layout']);
        foreach ($duplicated['layout'] as $element) {
            static::assertSame($originalConsumers, $element['acceptsContext']);
        }
        $id = Uuid::randomHex();
        $this->repository()->create([$this->layoutPayload($id, $duplicated['layout'])], Context::createDefaultContext());

        $stored = $this->reload($id)->getLayout();
        static::assertCount(2, $stored);
        foreach ($stored as $element) {
            $source = $element->contextDefinitions->getAllConsumers()['product']->source ?? null;
            static::assertSame($expectedSource, $source?->jsonSerialize());
        }
    }

    /**
     * @return iterable<string, array{list<string>, array{type: string, id: string}|null}>
     */
    public static function copiedMappingStates(): iterable
    {
        yield 'default mapping is copied' => [[], ['type' => 'root', 'id' => 'product']];
        yield 'deliberate unmapping is copied' => [['product'], null];
    }

    private function assertStoredDefaults(string $id): void
    {
        $element = $this->reload($id)->getLayout()[0];
        static::assertSame([], $element->contextDefinitions->getAllConsumers());
        static::assertTrue($element->property('showTaxInfo')?->asBool());
    }

    /**
     * @param array<string, mixed> $consumers
     */
    private function persistedProductElement(array $consumers): ContentLayoutEntity
    {
        $id = Uuid::randomHex();
        $this->repository()->create([$this->layoutPayload($id, [[
            'id' => 'product-element', 'component' => self::COMPONENT,
            'properties' => ['productId' => Uuid::randomHex()],
            'dataRequirements' => ['product' => ['source' => 'entity', 'config' => ['entity' => 'product', 'property' => 'productId']]],
            'acceptsContext' => $consumers,
        ]])], Context::createDefaultContext());

        return $this->reload($id);
    }

    private function live(string $layoutId): string
    {
        return static::getContainer()->get(LayoutRevisionService::class)->liveRevisionId($layoutId);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function mutate(string $action, array $payload): array
    {
        // a draft action carries the draft's root associations, a persisted one (`{layoutId}/...`) reads them from the layout
        $payload = str_contains($action, '/') ? $payload : ['rootAssociations' => [], ...$payload];
        $this->getBrowser()->jsonRequest('POST', '/api/_action/content-system/layout/' . $action, $payload);
        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<array<string, mixed>> $tree
     *
     * @return array<string, mixed>
     */
    private function layoutPayload(string $id, array $tree): array
    {
        return ['id' => $id, 'name' => 'Default mapping creation', 'version' => '1.0.0', 'rootSource' => 'product', 'rootAssociations' => [], 'layout' => $tree];
    }

    /**
     * @param list<array<string, mixed>> $elements
     *
     * @return array<string, mixed>|null
     */
    private function findElement(array $elements, string $component): ?array
    {
        foreach ($elements as $element) {
            if ($element['component'] === $component) {
                return $element;
            }

            foreach ($element['slots'] ?? [] as $children) {
                $found = $this->findElement($children, $component);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    private function assertDefaultMapping(mixed $element): void
    {
        static::assertIsArray($element);
        static::assertSame(self::COMPONENT, $element['component']);
        static::assertSame(['type' => 'root', 'id' => 'product'], $element['acceptsContext']['product']['source']);
        static::assertArrayHasKey('product', $element['dataRequirements']);
    }

    private function reload(string $id): ContentLayoutEntity
    {
        $layout = $this->repository()->search(new Criteria([$id]), Context::createDefaultContext())->getEntities()->first();
        static::assertInstanceOf(ContentLayoutEntity::class, $layout);

        return $layout;
    }

    /**
     * @return EntityRepository<ContentLayoutCollection>
     */
    private function repository(): EntityRepository
    {
        return static::getContainer()->get('content_layout.repository');
    }
}
