<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Mapping;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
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
class AttachmentMappingStateTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    /**
     * @param list<string> $unmappedPropertyKeys
     * @param array<string, mixed> $authoredProperties
     * @param list<string> $expectedMappedPropertyKeys
     */
    #[DataProvider('authoredStateProvider')]
    #[TestDox('keeps the authored mapping state of an element attached at the root of a draft: $_dataName')]
    public function testDraftRootAttachmentPreservesAuthoredState(array $unmappedPropertyKeys, array $authoredProperties, array $expectedMappedPropertyKeys): void
    {
        $source = $this->createAuthoredSource($unmappedPropertyKeys, $authoredProperties);
        static::assertSame($expectedMappedPropertyKeys, array_keys($source['acceptsContext'] ?? []), 'the authored source carries exactly the mappings the unmapping left');

        $copy = $this->mutate('attach-element', ['rootSource' => 'product', 'element' => $source, 'index' => 0])['layout'][0];

        static::assertNotSame($source['id'], $copy['id']);
        static::assertFalse($copy['properties']['showTaxInfo']);
        unset($source['id'], $copy['id']);
        static::assertEquals($source, $copy);
    }

    /**
     * @param list<string> $unmappedPropertyKeys
     * @param array<string, mixed> $authoredProperties
     * @param list<string> $expectedMappedPropertyKeys
     */
    #[DataProvider('authoredStateProvider')]
    #[TestDox('keeps the authored mapping state of an element attached nested in a container to a draft: $_dataName')]
    public function testDraftNestedAttachmentPreservesAuthoredState(array $unmappedPropertyKeys, array $authoredProperties, array $expectedMappedPropertyKeys): void
    {
        $source = $this->createAuthoredSource($unmappedPropertyKeys, $authoredProperties);
        static::assertSame($expectedMappedPropertyKeys, array_keys($source['acceptsContext'] ?? []), 'the authored source carries exactly the mappings the unmapping left');
        $incoming = ['id' => 'copied-container', 'component' => 'Sw:Grid:Container', 'slots' => ['content' => [$source]]];

        $attached = $this->mutate('attach-element', ['rootSource' => 'product', 'element' => $incoming, 'index' => 0])['layout'][0];

        static::assertNotSame($incoming['id'], $attached['id']);
        $copy = $attached['slots']['content'][0];
        static::assertNotSame($source['id'], $copy['id']);
        static::assertFalse($copy['properties']['showTaxInfo']);
        unset($source['id'], $copy['id']);
        static::assertEquals($source, $copy);
    }

    /**
     * @param list<string> $unmappedPropertyKeys
     * @param array<string, mixed> $authoredProperties
     * @param list<string> $expectedMappedPropertyKeys
     */
    #[DataProvider('authoredStateProvider')]
    #[TestDox('keeps the authored mapping state of an element attached at the root of a persisted layout: $_dataName')]
    public function testPersistedRootAttachmentPreservesAuthoredState(array $unmappedPropertyKeys, array $authoredProperties, array $expectedMappedPropertyKeys): void
    {
        $source = $this->createAuthoredSource($unmappedPropertyKeys, $authoredProperties);
        static::assertSame($expectedMappedPropertyKeys, array_keys($source['acceptsContext'] ?? []), 'the authored source carries exactly the mappings the unmapping left');
        $layoutId = $this->createLayout();

        $copy = $this->attachToLayout($layoutId, $source)['layout'][0];

        static::assertNotSame($source['id'], $copy['id']);
        static::assertFalse($copy['properties']['showTaxInfo']);
        unset($source['id'], $copy['id']);
        static::assertEquals($source, $copy);
        $storedCopy = $this->loadStoredLayout($layoutId)->getLayout()[0];
        static::assertFalse($storedCopy->property('showTaxInfo')?->asBool());
        $storedData = $storedCopy->jsonSerialize();
        unset($storedData['id']);
        static::assertEquals($source, $storedData);
    }

    /**
     * @param list<string> $unmappedPropertyKeys
     * @param array<string, mixed> $authoredProperties
     * @param list<string> $expectedMappedPropertyKeys
     */
    #[DataProvider('authoredStateProvider')]
    #[TestDox('keeps the authored mapping state of an element attached nested in a container to a persisted layout: $_dataName')]
    public function testPersistedNestedAttachmentPreservesAuthoredState(array $unmappedPropertyKeys, array $authoredProperties, array $expectedMappedPropertyKeys): void
    {
        $source = $this->createAuthoredSource($unmappedPropertyKeys, $authoredProperties);
        static::assertSame($expectedMappedPropertyKeys, array_keys($source['acceptsContext'] ?? []), 'the authored source carries exactly the mappings the unmapping left');
        $incoming = ['id' => 'copied-container', 'component' => 'Sw:Grid:Container', 'slots' => ['content' => [$source]]];
        $layoutId = $this->createLayout();

        $attached = $this->attachToLayout($layoutId, $incoming)['layout'][0];

        static::assertNotSame($incoming['id'], $attached['id']);
        $copy = $attached['slots']['content'][0];
        static::assertNotSame($source['id'], $copy['id']);
        static::assertFalse($copy['properties']['showTaxInfo']);
        unset($source['id'], $copy['id']);
        static::assertEquals($source, $copy);
        $storedCopy = $this->loadStoredLayout($layoutId)->getLayout()[0]->slots['content'][0];
        static::assertFalse($storedCopy->property('showTaxInfo')?->asBool());
        $storedData = $storedCopy->jsonSerialize();
        unset($storedData['id']);
        static::assertEquals($source, $storedData);
    }

    /**
     * @return iterable<string, array{list<string>, array<string, mixed>, list<string>}>
     */
    public static function authoredStateProvider(): iterable
    {
        yield 'retains its existing mapping' => [[], ['showTaxInfo' => false], ['product']];
        yield 'retains deliberate unmapping' => [['product'], ['showTaxInfo' => false], []];
        yield 'retains a selected product without remapping' => [['product'], ['showTaxInfo' => false, 'productId' => Uuid::randomHex()], []];
    }

    public function testReattachingAnOrphanPreservesTheSelectedProduct(): void
    {
        $body = $this->mutate('insert-element', ['rootSource' => 'product', 'type' => 'Sw:Grid:Container']);
        $containerId = $body['layout'][0]['id'];
        $body = $this->mutate('insert-element', [
            'rootSource' => 'product',
            'layout' => $body['layout'],
            'type' => 'Sw:Product:PriceDisplay',
            'parentElementId' => $containerId,
            'slot' => 'content',
        ]);
        $body = $this->mutate('unmap-property', [
            'rootSource' => 'product',
            'layout' => $body['layout'],
            'elementId' => $body['layout'][0]['slots']['content'][0]['id'],
            'propertyKey' => 'product',
        ]);
        $selectedProductId = Uuid::randomHex();
        $body['layout'][0]['slots']['content'][0]['properties']['productId'] = $selectedProductId;
        $body = $this->mutate('replace-element', [
            'rootSource' => 'product',
            'layout' => $body['layout'],
            'elementId' => $containerId,
            'newType' => 'Sw:Product:Manufacturer',
        ]);
        static::assertCount(1, $body['orphaned']);
        $orphan = $body['orphaned'][0];
        static::assertArrayNotHasKey('acceptsContext', $orphan);

        $restored = $this->mutate('attach-element', [
            'rootSource' => 'product',
            'layout' => $body['layout'],
            'element' => $orphan,
        ])['layout'][1];

        static::assertNotSame($orphan['id'], $restored['id']);
        static::assertArrayNotHasKey('acceptsContext', $restored);
        static::assertSame($selectedProductId, $restored['properties']['productId']);
    }

    /**
     * Inserts a price display, unmaps the given properties through the API and authors the given property values.
     *
     * @param list<string> $unmappedPropertyKeys
     * @param array<string, mixed> $authoredProperties
     *
     * @return array<string, mixed>
     */
    private function createAuthoredSource(array $unmappedPropertyKeys, array $authoredProperties): array
    {
        $body = $this->mutate('insert-element', [
            'rootSource' => 'product',
            'type' => 'Sw:Product:PriceDisplay',
        ]);
        foreach ($unmappedPropertyKeys as $propertyKey) {
            $body = $this->mutate('unmap-property', [
                'rootSource' => 'product',
                'layout' => $body['layout'],
                'elementId' => $body['layout'][0]['id'],
                'propertyKey' => $propertyKey,
            ]);
        }
        $source = $body['layout'][0];
        $source['properties'] = array_replace($source['properties'], $authoredProperties);

        return $source;
    }

    private function createLayout(): string
    {
        $layoutId = Uuid::randomHex();
        $this->repository()->create([[
            'id' => $layoutId,
            'name' => 'Attachment preserves authored mapping state',
            'version' => '1.0.0',
            'rootSource' => 'product',
            'rootAssociations' => [],
            'layout' => [['id' => 'existing-container', 'component' => 'Sw:Grid:Container']],
        ]], Context::createDefaultContext());

        return $layoutId;
    }

    /**
     * @param array<string, mixed> $element
     *
     * @return array<string, mixed>
     */
    private function attachToLayout(string $layoutId, array $element): array
    {
        return $this->mutate($layoutId . '/attach-element', [
            'element' => $element,
            'index' => 0,
            'expectedHeadRevisionId' => static::getContainer()->get(LayoutRevisionService::class)->liveRevisionId($layoutId),
        ]);
    }

    private function loadStoredLayout(string $layoutId): ContentLayoutEntity
    {
        $stored = $this->repository()->search(new Criteria([$layoutId]), Context::createDefaultContext())->getEntities()->first();
        static::assertInstanceOf(ContentLayoutEntity::class, $stored);

        return $stored;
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
     * @return EntityRepository<ContentLayoutCollection>
     */
    private function repository(): EntityRepository
    {
        return static::getContainer()->get('content_layout.repository');
    }
}
