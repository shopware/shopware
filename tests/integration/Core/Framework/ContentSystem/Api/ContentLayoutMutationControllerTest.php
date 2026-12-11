<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Diagnostics\ViolationCode;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\EntityLoader\EntityLoaderConfig;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutEntity;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\NotFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\RoutingException;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeLoader;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\Constraints\Collection;

/**
 * @internal
 */
#[Package('framework')]
class ContentLayoutMutationControllerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    private const BASE_URL = '/api/_action/content-system/layout/';

    private IdsCollection $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ids = new IdsCollection();
    }

    #[TestDox('inserts an element and commits the re-resolved layout to storage')]
    public function testInsertElementPersistsToStorage(): void
    {
        $layoutId = $this->createLayout([$this->element('block-a', TestElementTypeLoader::RESOLVABLE)]);

        $body = $this->mutate('insert-element', $layoutId, [
            'type' => TestElementTypeLoader::RESOLVABLE,
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        static::assertSame('block-a', $body['layout'][0]['id']);
        $inserted = $body['layout'][1];
        static::assertNotSame('block-a', $inserted['id']);
        static::assertSame(TestElementTypeLoader::RESOLVABLE, $inserted['component']);

        $stored = $this->reload($layoutId)->getLayout();
        static::assertSame(['block-a', $inserted['id']], array_map(static fn (StoredElement $element): string => $element->id, $stored));
        static::assertSame(TestElementTypeLoader::RESOLVABLE, $stored[1]->component);
    }

    public function testMapPropertyPersistsTheAuthoredMapping(): void
    {
        $layoutId = $this->createLayout([[
            'id' => 'mapped-image',
            'component' => 'Sw:Media:Image',
            'properties' => ['height' => '250px', 'mediaId' => '0188fa1b2c3d4e5f6a7b8c9d0e1f2a40'],
            'dataRequirements' => ['media' => ['key' => 'media', 'source' => 'entity', 'config' => ['entity' => 'media', 'property' => 'mediaId']]],
        ]]);
        $source = ['type' => 'root', 'id' => 'category', 'path' => 'media'];
        $this->getBrowser(permissions: ['content_layout:read', 'content_layout:update']);

        $body = $this->mutate('map-property', $layoutId, [
            'elementId' => 'mapped-image',
            'propertyKey' => 'media',
            'source' => $source,
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        static::assertSame($source, $body['layout'][0]['acceptsContext']['media']['source']);
        static::assertSame(['mapped-image'], $body['affectedElementIds']);
        $saved = $this->reload($layoutId)->getLayout()[0];
        static::assertSame($source, $saved->contextDefinitions->getAllConsumers()['media']->source?->jsonSerialize());
        static::assertSame('250px', $saved->property('height')?->asString());
    }

    #[TestDox('writes an item-scoped mapping for an element inside a repeated slot')]
    public function testMapPropertyPersistsAnItemMapping(): void
    {
        $layoutId = $this->createLayout([$this->listing([$this->image('card-image')])]);
        $source = ['type' => 'root', 'id' => 'product', 'path' => 'cover'];
        $this->getBrowser(permissions: ['content_layout:read', 'content_layout:update']);

        $body = $this->mutate('map-property', $layoutId, [
            'elementId' => 'card-image',
            'propertyKey' => 'media',
            'source' => $source,
            'scope' => 'item',
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        static::assertSame(['card-image'], $body['affectedElementIds']);
        $consumer = $this->reload($layoutId)->getLayout()[0]->slots['product-card'][0]->contextDefinitions->getAllConsumers()['media'];
        static::assertSame('item', $consumer->scope->value);
        static::assertSame($source, $consumer->source?->jsonSerialize());
    }

    #[TestDox('rejects an item-scoped mapping outside every repeated slot without writing')]
    public function testMapPropertyRejectsAnItemMappingOutsideARepeatedSlot(): void
    {
        $layoutId = $this->createLayout([$this->image('page-image')]);

        $this->request('map-property', $layoutId, [
            'elementId' => 'page-image',
            'propertyKey' => 'media',
            'source' => ['type' => 'root', 'id' => 'product', 'path' => 'cover'],
            'scope' => 'item',
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);
        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        $body = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertContains(ContentSystemException::ITEM_MAPPING_OUTSIDE_REPEATED_SLOT, array_column($body['errors'], 'code'));
        static::assertSame([], $this->reload($layoutId)->getLayout()[0]->contextDefinitions->getAllConsumers());
    }

    public function testMapPropertyRejectsAScopeAMappingCannotHave(): void
    {
        $layoutId = $this->createLayout([$this->listing([$this->image('card-image')])]);

        $this->request('map-property', $layoutId, [
            'elementId' => 'card-image',
            'propertyKey' => 'media',
            'source' => ['type' => 'root', 'id' => 'product', 'path' => 'cover'],
            'scope' => 'parent',
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        static::assertSame(Response::HTTP_BAD_REQUEST, $this->getBrowser()->getResponse()->getStatusCode());
        static::assertSame([], $this->reload($layoutId)->getLayout()[0]->slots['product-card'][0]->contextDefinitions->getAllConsumers());
    }

    public function testMapPropertyRequiresUpdatePrivilege(): void
    {
        $layoutId = $this->createLayout([$this->element('image', TestElementTypeLoader::RESOLVABLE)]);
        $browser = $this->getBrowser(permissions: ['content_layout:read']);

        $browser->jsonRequest('POST', self::BASE_URL . $layoutId . '/map-property', [
            'elementId' => 'image',
            'propertyKey' => 'media',
            'source' => ['type' => 'root', 'id' => 'category', 'path' => 'media'],
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        $this->assertMissingPrivilege('content_layout:update');
        static::assertSame([], $this->reload($layoutId)->getLayout()[0]->contextDefinitions->getAllConsumers());
    }

    public function testMapPropertyRejectsAMalformedSourceWithoutWriting(): void
    {
        $layoutId = $this->createLayout([[
            'id' => 'mapped-image',
            'component' => 'Sw:Media:Image',
            'properties' => ['height' => '250px', 'mediaId' => '0188fa1b2c3d4e5f6a7b8c9d0e1f2a40'],
            'dataRequirements' => ['media' => ['key' => 'media', 'source' => 'entity', 'config' => ['entity' => 'media', 'property' => 'mediaId']]],
        ]]);

        $this->request('map-property', $layoutId, [
            'elementId' => 'mapped-image',
            'propertyKey' => 'media',
            'source' => ['type' => 'root', 'id' => ''],
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);
        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        $body = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertContains(ContentSystemException::INVALID_MAPPING_SOURCE, array_column($body['errors'], 'code'));
        $saved = $this->reload($layoutId)->getLayout()[0];
        static::assertSame([], $saved->contextDefinitions->getAllConsumers());
        static::assertSame('250px', $saved->property('height')?->asString());
    }

    #[TestDox('rejects a mutation naming a stale live revision (409) without writing')]
    public function testStaleVersionConflictDoesNotWrite(): void
    {
        $layoutId = $this->createLayout([
            $this->element('block-a', TestElementTypeLoader::RESOLVABLE),
            $this->element('block-b', TestElementTypeLoader::RESOLVABLE),
        ]);

        $this->request('remove-element', $layoutId, [
            'elementId' => 'block-a',
            'expectedHeadRevisionId' => $this->ids->get('stale-revision'),
        ]);

        static::assertSame(Response::HTTP_CONFLICT, $this->getBrowser()->getResponse()->getStatusCode());
        static::assertSame(['block-a', 'block-b'], $this->layoutIds($layoutId));
    }

    #[TestDox('rejects a second writer that started from the same version once the first has committed')]
    public function testTwoWritersFromSameVersionYieldOneConflict(): void
    {
        $layoutId = $this->createLayout([
            $this->element('block-a', TestElementTypeLoader::RESOLVABLE),
            $this->element('block-b', TestElementTypeLoader::RESOLVABLE),
        ]);

        $token = $this->live($layoutId);

        $this->mutate('remove-element', $layoutId, ['elementId' => 'block-a', 'expectedHeadRevisionId' => $token]);

        $this->request('remove-element', $layoutId, ['elementId' => 'block-b', 'expectedHeadRevisionId' => $token]);

        static::assertSame(Response::HTTP_CONFLICT, $this->getBrowser()->getResponse()->getStatusCode());
        static::assertSame(['block-b'], $this->layoutIds($layoutId));
    }

    #[TestDox('answers the live revision it wrote, which the next mutation names')]
    public function testTheAnsweredLiveRevisionGuardsTheNextMutation(): void
    {
        $layoutId = $this->createLayout([
            $this->element('block-a', TestElementTypeLoader::RESOLVABLE),
            $this->element('block-b', TestElementTypeLoader::RESOLVABLE),
        ]);

        $inserted = $this->mutate('insert-element', $layoutId, ['type' => TestElementTypeLoader::RESOLVABLE, 'expectedHeadRevisionId' => $this->live($layoutId)]);
        static::assertSame($this->live($layoutId), $inserted['liveRevisionId']);

        $this->mutate('remove-element', $layoutId, ['elementId' => 'block-a', 'expectedHeadRevisionId' => $inserted['liveRevisionId']]);

        static::assertNotContains('block-a', $this->layoutIds($layoutId));
    }

    #[TestDox('rejects a persisted edit that breaks resolvability for a bound source without writing')]
    public function testGateRejectsResolvabilityBreakingEditForBoundLayout(): void
    {
        $layoutId = $this->createLayout([$this->element('block-a', TestElementTypeLoader::RESOLVABLE)]);
        $this->bindCategory($layoutId);

        $this->request('replace-element', $layoutId, [
            'elementId' => 'block-a',
            'newType' => TestElementTypeLoader::UNRESOLVABLE,
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());

        // assert the stable violation code (the wire contract), not the human-readable message text
        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertContains(ViolationCode::UnresolvedRequired->value, array_column($body['errors'], 'code'));
        static::assertSame(TestElementTypeLoader::RESOLVABLE, $this->reload($layoutId)->getLayout()[0]->component);
    }

    #[TestDox('persists a replace that detaches slot content and returns the orphans for re-attachment')]
    public function testReplaceDetachingContentReportsOrphans(): void
    {
        $layoutId = $this->createLayout([$this->parentWithDetachableKid()]);

        $body = $this->mutate('replace-element', $layoutId, [
            'elementId' => 'parent',
            'newType' => TestElementTypeLoader::RESOLVABLE,
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        static::assertSame(['kid'], array_column($body['orphaned'], 'id'));
        static::assertSame('Kid headline', $body['orphaned'][0]['properties']['headline']);
        static::assertSame(['grandkid'], array_column($body['orphaned'][0]['slots']['content'], 'id'));
        static::assertSame([], $this->reload($layoutId)->getLayout()[0]->slots);
    }

    #[TestDox('attaches a returned orphan subtree to a stored layout with a server-minted id')]
    public function testAttachElementPersistsToStorage(): void
    {
        $layoutId = $this->createLayout([$this->element('block-a', TestElementTypeLoader::RESOLVABLE)]);

        $body = $this->mutate('attach-element', $layoutId, [
            'element' => $this->element('incoming', TestElementTypeLoader::RESOLVABLE),
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        static::assertCount(2, $body['layout']);
        static::assertCount(2, $this->reload($layoutId)->getLayout());
        static::assertNotContains('incoming', $this->layoutIds($layoutId));
    }

    #[TestDox('re-attaches an orphan returned by a persisted replace, recovering the detached subtree')]
    public function testReplaceOrphanCanBeReattached(): void
    {
        $layoutId = $this->createLayout([$this->parentWithDetachableKid()]);

        // a replace into a type without that slot detaches the child and hands it back as an orphan
        $replaced = $this->mutate('replace-element', $layoutId, [
            'elementId' => 'parent',
            'newType' => TestElementTypeLoader::RESOLVABLE,
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);
        static::assertCount(1, $replaced['orphaned']);

        // feed the returned orphan straight back to attach to recover it at the root
        $reattached = $this->mutate('attach-element', $layoutId, [
            'element' => $replaced['orphaned'][0],
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        static::assertSame('parent', $reattached['layout'][0]['id']);
        $attached = $reattached['layout'][1];
        static::assertNotSame('kid', $attached['id']);
        static::assertSame(TestElementTypeLoader::DEFAULTED_PRIMITIVE, $attached['component']);
        static::assertSame('Kid headline', $attached['properties']['headline']);

        $stored = $this->reload($layoutId)->getLayout();
        static::assertCount(2, $stored);
        static::assertSame($attached['id'], $stored[1]->id);
        static::assertSame(TestElementTypeLoader::DEFAULTED_PRIMITIVE, $stored[1]->component);
        static::assertSame('Kid headline', $stored[1]->property('headline')?->asString());
    }

    #[TestDox('returns 404 for a mutation targeting an unknown layout id')]
    public function testUnknownLayoutReturnsNotFound(): void
    {
        $this->request('remove-element', $this->ids->get('unknown-layout'), ['elementId' => 'block-a', 'expectedHeadRevisionId' => $this->ids->get('stale-revision')]);

        $this->assertErrorCode(Response::HTTP_NOT_FOUND, ContentSystemException::CONTENT_LAYOUT_NOT_FOUND);
    }

    #[TestDox('reorders two stored root elements via a persisted move and commits the new order')]
    public function testMoveElementPersistsToStorage(): void
    {
        $layoutId = $this->createLayout([
            $this->element('block-a', TestElementTypeLoader::RESOLVABLE),
            $this->element('block-b', TestElementTypeLoader::RESOLVABLE),
        ]);

        $body = $this->mutate('move-element', $layoutId, ['elementId' => 'block-b', 'index' => 0, 'expectedHeadRevisionId' => $this->live($layoutId)]);

        static::assertSame(['block-b', 'block-a'], array_column($body['layout'], 'id'));
        static::assertSame(['block-b', 'block-a'], $this->layoutIds($layoutId));
    }

    #[TestDox('duplicates a stored element with its properties and nested slot under server-minted ids and commits the clone')]
    public function testDuplicateElementPersistsToStorage(): void
    {
        $source = ['id' => 'block-a', 'component' => TestElementTypeLoader::DEFAULTED_PRIMITIVE, 'properties' => ['headline' => 'Authored headline']];
        $source['slots'] = ['content' => [$this->element('child', TestElementTypeLoader::RESOLVABLE)]];
        $layoutId = $this->createLayout([$source]);

        $body = $this->mutate('duplicate-element', $layoutId, ['elementId' => 'block-a', 'expectedHeadRevisionId' => $this->live($layoutId)]);

        static::assertSame('block-a', $body['layout'][0]['id']);
        $clone = $body['layout'][1];
        static::assertNotSame('block-a', $clone['id']);
        static::assertSame(TestElementTypeLoader::DEFAULTED_PRIMITIVE, $clone['component']);
        static::assertSame('Authored headline', $clone['properties']['headline']);
        $cloneChildIds = array_column($clone['slots']['content'], 'id');
        static::assertCount(1, $cloneChildIds);
        static::assertNotSame('child', $cloneChildIds[0]);
        static::assertEqualsCanonicalizing([$clone['id'], $cloneChildIds[0]], array_values($body['affectedElementIds']));

        $stored = $this->reload($layoutId)->getLayout();
        static::assertCount(2, $stored);
        static::assertSame($clone['id'], $stored[1]->id);
        static::assertSame('Authored headline', $stored[1]->property('headline')?->asString());
        static::assertSame($cloneChildIds, array_map(static fn (StoredElement $element): string => $element->id, $stored[1]->slots['content']));
    }

    #[TestDox('wraps two stored sibling roots into a freshly minted container and commits it')]
    public function testWrapElementsPersistsToStorage(): void
    {
        $layoutId = $this->createLayout([
            $this->element('block-a', TestElementTypeLoader::RESOLVABLE),
            $this->element('block-b', TestElementTypeLoader::RESOLVABLE),
        ]);

        $body = $this->mutate('wrap-elements', $layoutId, [
            'elementIds' => ['block-a', 'block-b'],
            'containerType' => TestElementTypeLoader::RESOLVABLE,
            'slot' => 'content',
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        static::assertCount(1, $body['layout']);
        static::assertCount(1, $this->reload($layoutId)->getLayout());
        static::assertContains('block-a', $body['affectedElementIds']);
        static::assertContains('block-b', $body['affectedElementIds']);
        // the two roots are nested inside the new container's slot, not silently dropped or orphaned
        static::assertSame([], $body['orphaned']);
        static::assertSame(['block-a', 'block-b'], array_column($body['layout'][0]['slots']['content'], 'id'));
        static::assertSame(
            ['block-a', 'block-b'],
            array_map(static fn (StoredElement $element): string => $element->id, $this->reload($layoutId)->getLayout()[0]->slots['content']),
        );
    }

    #[TestDox('unwraps a stored container, hoists its children to the root, and reports nothing dropped')]
    public function testUnwrapElementPersistsToStorage(): void
    {
        $container = $this->element('container', TestElementTypeLoader::RESOLVABLE);
        $container['slots'] = ['content' => [
            $this->element('block-a', TestElementTypeLoader::RESOLVABLE),
            $this->element('block-b', TestElementTypeLoader::RESOLVABLE),
        ]];
        $layoutId = $this->createLayout([$container]);

        $body = $this->mutate('unwrap-element', $layoutId, ['containerElementId' => 'container', 'expectedHeadRevisionId' => $this->live($layoutId)]);

        static::assertSame(['block-a', 'block-b'], array_column($body['layout'], 'id'));
        static::assertSame(['block-a', 'block-b'], $this->layoutIds($layoutId));
        // the property-free, wiring-free container holds nothing the hoisted children cannot keep
        static::assertSame([], $body['droppedWiring']);
        static::assertSame([], $body['droppedProperties']);
    }

    #[TestDox('rejects a live mutation without the live revision it replaces with a 400, without writing')]
    public function testLiveMutationWithoutTheLiveRevisionIsABadRequest(): void
    {
        $layoutId = $this->createLayout([$this->element('block-a', TestElementTypeLoader::RESOLVABLE)]);

        $this->request('remove-element', $layoutId, ['elementId' => 'block-a']);

        $this->assertErrorCode(Response::HTTP_BAD_REQUEST, RoutingException::MISSING_REQUEST_PARAMETER_CODE);
        static::assertSame(['block-a'], $this->layoutIds($layoutId));
    }

    #[TestDox('rejects an upper-case live revision with a 400 instead of a conflict, without writing')]
    public function testUpperCaseLiveRevisionIsABadRequest(): void
    {
        $layoutId = $this->createLayout([$this->element('block-a', TestElementTypeLoader::RESOLVABLE)]);

        $this->request('remove-element', $layoutId, ['elementId' => 'block-a', 'expectedHeadRevisionId' => strtoupper($this->live($layoutId))]);

        $this->assertErrorCode(Response::HTTP_BAD_REQUEST, ContentSystemException::INVALID_REVISION_ID);
        static::assertSame(['block-a'], $this->layoutIds($layoutId));
    }

    #[TestDox('rejects an unknown request field on a persisted mutation with a 400 and the unknownRequestField code without writing')]
    public function testRejectsUnknownRequestField(): void
    {
        $layoutId = $this->createLayout([$this->element('block-a', TestElementTypeLoader::RESOLVABLE)]);

        $this->request('insert-element', $layoutId, [
            'type' => TestElementTypeLoader::RESOLVABLE,
            'expectedHeadRevisionId' => $this->live($layoutId),
            'entityType' => 'product',
        ]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertContains(ContentSystemException::UNKNOWN_REQUEST_FIELD, array_column($body['errors'], 'code'));
        static::assertSame(['block-a'], $this->layoutIds($layoutId));
    }

    #[TestDox('rejects a structurally impossible persisted op (unknown element id) with a 400 without writing')]
    public function testStructuralImpossibilityReturnsBadRequest(): void
    {
        $layoutId = $this->createLayout([$this->element('block-a', TestElementTypeLoader::RESOLVABLE)]);

        $this->request('remove-element', $layoutId, ['elementId' => 'ghost', 'expectedHeadRevisionId' => $this->live($layoutId)]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());

        // confirm this is the structural-impossibility 400 (unknown target), not a payload-binding 400
        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertContains(ContentSystemException::MUTATION_TARGET_NOT_FOUND, array_column($body['errors'], 'code'));
        static::assertSame(['block-a'], $this->layoutIds($layoutId));
    }

    // These three tests cover the negative paths that need no shipped specification, and double as the
    // persisted bind-element route-wiring check: an app-level error (not a Symfony 404 route-not-found body)
    // proves the request reached ContentLayoutMutationController::bind(). The positive round trip against the
    // real shipped core:Sw:Media:Image default follows below.
    #[TestDox('returns 404 for a bind-element mutation targeting an unknown layout id')]
    public function testBindElementUnknownLayoutReturnsNotFound(): void
    {
        $this->request('bind-element', $this->ids->get('unknown-layout'), [
            'elementId' => 'block-a',
            'bindingSpecificationId' => 'core:Sw:Media:Image',
            'expectedHeadRevisionId' => $this->ids->get('stale-revision'),
        ]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertContains(ContentSystemException::CONTENT_LAYOUT_NOT_FOUND, array_column($body['errors'], 'code'));
    }

    #[TestDox('rejects a bind-element mutation with a stale expected version (409) without writing')]
    public function testBindElementStaleVersionConflictDoesNotWrite(): void
    {
        $layoutId = $this->createLayout([$this->element('block-a', TestElementTypeLoader::RESOLVABLE)]);

        $this->request('bind-element', $layoutId, [
            'elementId' => 'block-a',
            'bindingSpecificationId' => 'core:Sw:Media:Image',
            'expectedHeadRevisionId' => $this->ids->get('stale-revision'),
        ]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertContains(ContentSystemException::LAYOUT_VERSION_CONFLICT, array_column($body['errors'], 'code'));
        static::assertSame(['block-a'], $this->layoutIds($layoutId));
    }

    #[TestDox('rejects an unknown bindingSpecificationId on a persisted bind with a 400 without writing')]
    public function testBindElementRejectsUnknownBindingSpecification(): void
    {
        $layoutId = $this->createLayout([$this->element('block-a', TestElementTypeLoader::RESOLVABLE)]);
        $before = $this->reload($layoutId)->getLayout();

        $this->request('bind-element', $layoutId, [
            'elementId' => 'block-a',
            'bindingSpecificationId' => 'ghost:not-a-spec',
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertContains(ContentSystemException::BINDING_SPECIFICATION_NOT_FOUND, array_column($body['errors'], 'code'));
        static::assertEquals($before, $this->reload($layoutId)->getLayout());
    }

    #[TestDox('inlines the core Sw:Media:Image default specification\'s wiring and attribution on a persisted bind, committing it to storage')]
    public function testBindElementPersistsCoreSpecificationWiringAndAttribution(): void
    {
        // media is required with no parent-provided context on this layout's "category" root source, so the
        // element must already carry stored wiring for it up front: an unresolved required reference fails
        // write validation on the create() below, before bind-element is ever reached. Since that stored
        // wiring's loader has its own required propertyReference key (mediaId), mediaId must be seeded too,
        // or the create() would instead fail on an unfilled required input. No attributedSpecifications entry
        // is seeded, so the subsequent bind-element call is what adds the attribution asserted below.
        $layoutId = $this->createLayout([
            [
                'id' => 'img-1',
                'component' => 'Sw:Media:Image',
                'properties' => ['mediaId' => 'a-media-id'],
                'dataRequirements' => [
                    'media' => ['source' => 'entity', 'config' => ['entity' => 'media', 'property' => 'mediaId']],
                ],
            ],
        ]);

        $body = $this->mutate('bind-element', $layoutId, [
            'elementId' => 'img-1',
            'bindingSpecificationId' => 'core:Sw:Media:Image',
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        static::assertSame(
            ['key' => 'media', 'source' => 'entity', 'config' => ['entity' => 'media', 'property' => 'mediaId']],
            $body['layout'][0]['dataRequirements']['media']
        );
        static::assertSame(['media' => 'core:Sw:Media:Image'], $body['layout'][0]['attributedSpecifications']);

        // the reload asserts the exact persisted wiring, not just that some entry exists under 'media'
        $stored = $this->reload($layoutId)->getLayout()[0];
        static::assertSame(['media' => 'core:Sw:Media:Image'], $stored->attributedSpecifications);

        $requirement = $stored->dataRequirements['media'];
        static::assertSame('entity', $requirement->source);
        static::assertInstanceOf(EntityLoaderConfig::class, $requirement->config);
        static::assertSame('media', $requirement->config->entity);
        static::assertSame('mediaId', $requirement->config->property);
    }

    #[TestDox('auto-applies the core Sw:Media:Image default specification on a persisted replace to the image type carrying no bindingSpecificationId, committing the fill-applied wiring and attribution to storage')]
    public function testReplaceElementAutoAppliesCoreDefaultAndPersists(): void
    {
        // replace-element carries no bindingSpecificationId at all, so the media wiring and attribution can only
        // come from the new type's auto-applied default (the byType()/isDefault() fill path), not from any explicit
        // apply(): a wrong-result regression in that fill path leaves media unwired here. The stored element carries
        // the mediaId storage key up front (an undeclared key, first-class in storage), which ReplaceElement carries
        // onto the image, so the required media reference is filled and the persist gate passes.
        $layoutId = $this->createLayout([
            ['id' => 'el', 'component' => TestElementTypeLoader::RESOLVABLE, 'properties' => ['mediaId' => 'a-media-id']],
        ]);

        $body = $this->mutate('replace-element', $layoutId, [
            'elementId' => 'el',
            'newType' => 'Sw:Media:Image',
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        $replaced = $body['layout'][0];
        static::assertSame(
            ['key' => 'media', 'source' => 'entity', 'config' => ['entity' => 'media', 'property' => 'mediaId']],
            $replaced['dataRequirements']['media']
        );
        static::assertSame(['media' => 'core:Sw:Media:Image'], $replaced['attributedSpecifications']);
        static::assertSame('a-media-id', $replaced['properties']['mediaId']);

        // the reload asserts the fill-applied wiring and attribution survived persistence: the write-boundary
        // AttributionReconciler keeps the attribution because the element's media wiring still matches the default's binding for that key.
        $stored = $this->reload($layoutId)->getLayout()[0];
        static::assertSame(['media' => 'core:Sw:Media:Image'], $stored->attributedSpecifications);

        $mediaId = $stored->property('mediaId');
        static::assertNotNull($mediaId);
        static::assertSame('a-media-id', $mediaId->asString());

        $requirement = $stored->dataRequirements['media'];
        static::assertSame('entity', $requirement->source);
        static::assertInstanceOf(EntityLoaderConfig::class, $requirement->config);
        static::assertSame('media', $requirement->config->entity);
        static::assertSame('mediaId', $requirement->config->property);
    }

    #[TestDox('commits a two-language map that a repository re-read returns')]
    public function testUpdatePropertiesCommitsALanguageMap(): void
    {
        $layoutId = $this->createLayout([$this->translatableElement('block-a', [Defaults::LANGUAGE_SYSTEM => 'Autumn sale'])]);
        $map = [Defaults::LANGUAGE_SYSTEM => 'Autumn sale', $this->secondLanguageId() => 'Herbstschlussverkauf'];

        $this->mutate('update-element-properties', $layoutId, [
            'elementId' => 'block-a',
            'values' => ['label' => $map],
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        $stored = $this->reload($layoutId)->getLayout()[0]->property('label');
        static::assertNotNull($stored);
        static::assertEquals($map, $stored->jsonSerialize());
    }

    #[TestDox('rejects a second property update naming the replaced live revision with a 409 and leaves the committed map in place')]
    public function testUpdatePropertiesStaleVersionLeavesTheMapUnchanged(): void
    {
        $layoutId = $this->createLayout([$this->translatableElement('block-a', [Defaults::LANGUAGE_SYSTEM => 'Autumn sale'])]);

        $stale = $this->live($layoutId);
        $this->mutate('update-element-properties', $layoutId, [
            'elementId' => 'block-a',
            'values' => ['label' => [Defaults::LANGUAGE_SYSTEM => 'Winter sale']],
            'expectedHeadRevisionId' => $stale,
        ]);

        $this->request('update-element-properties', $layoutId, [
            'elementId' => 'block-a',
            'values' => ['label' => [Defaults::LANGUAGE_SYSTEM => 'Spring sale']],
            'expectedHeadRevisionId' => $stale,
        ]);

        static::assertSame(Response::HTTP_CONFLICT, $this->getBrowser()->getResponse()->getStatusCode());

        $stored = $this->reload($layoutId)->getLayout()[0]->property('label');
        static::assertNotNull($stored);
        static::assertEquals([Defaults::LANGUAGE_SYSTEM => 'Winter sale'], $stored->jsonSerialize());
    }

    #[TestDox('reports a map entry for a language id no language row carries as a dangling-language warning')]
    public function testUpdatePropertiesReportsADanglingLanguage(): void
    {
        $layoutId = $this->createLayout([$this->translatableElement('block-a', [Defaults::LANGUAGE_SYSTEM => 'Autumn sale'])]);

        $body = $this->mutate('update-element-properties', $layoutId, [
            'elementId' => 'block-a',
            'values' => ['label' => [Defaults::LANGUAGE_SYSTEM => 'Autumn sale', $this->ids->get('no-such-language') => 'Ghost']],
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        $violations = array_values(array_filter(
            $body['diagnostics']['violations'],
            static fn (array $violation): bool => $violation['code'] === ViolationCode::DanglingLanguage->value,
        ));

        static::assertCount(1, $violations);
        static::assertSame('block-a', $violations[0]['elementId']);
        static::assertSame('label', $violations[0]['key']);
        static::assertSame('warning', $violations[0]['severity']);
        static::assertStringContainsString($this->ids->get('no-such-language'), $violations[0]['message']);
    }

    #[TestDox('commits the reseeded type default when a persisted update removes a defaulted key')]
    public function testUpdatePropertiesCommitsTheReseededDefault(): void
    {
        $layoutId = $this->createLayout([[
            'id' => 'block-a',
            'component' => TestElementTypeLoader::DEFAULTED_PRIMITIVE,
            'properties' => ['headline' => 'Authored headline'],
        ]]);

        // the operation drops the key and overlays no default; the write-boundary seeder is what puts it back
        $this->mutate('update-element-properties', $layoutId, [
            'elementId' => 'block-a',
            'removeKeys' => ['headline'],
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        $stored = $this->reload($layoutId)->getLayout()[0]->property('headline');
        static::assertNotNull($stored);
        static::assertSame('Seeded headline', $stored->asString());
    }

    #[TestDox('commits the reseeded type default of a translatable key as a one-entry language map under the anchor language, not as a bare scalar')]
    public function testUpdatePropertiesCommitsTheReseededTranslatableDefaultAsALanguageMap(): void
    {
        $layoutId = $this->createLayout([[
            'id' => 'block-a',
            'component' => TestElementTypeLoader::DEFAULTED_TRANSLATABLE,
            'properties' => ['tagline' => [Defaults::LANGUAGE_SYSTEM => 'Authored tagline']],
        ]]);

        // same removal as the non-translatable case above; what differs is the shape the seeder puts back, which
        // PropertyType::storedDefault() decides: a translatable declaration seeds its default under the anchor
        // language rather than storing the bare scalar
        $this->mutate('update-element-properties', $layoutId, [
            'elementId' => 'block-a',
            'removeKeys' => ['tagline'],
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        $stored = $this->reload($layoutId)->getLayout()[0]->property('tagline');
        static::assertNotNull($stored);
        static::assertEquals([Defaults::LANGUAGE_SYSTEM => 'Seeded tagline'], $stored->jsonSerialize());
    }

    #[TestDox('refuses the persisted update-element-properties route to a user holding only the read and translate privileges, without writing')]
    public function testUpdatePropertiesIsForbiddenToATranslator(): void
    {
        $map = [Defaults::LANGUAGE_SYSTEM => 'Autumn sale'];
        $layoutId = $this->createLayout([$this->translatableElement('block-a', $map)]);
        $this->actAs(['content_layout:read', 'content_layout:translate']);

        $this->request('update-element-properties', $layoutId, [
            'elementId' => 'block-a',
            'values' => ['label' => [Defaults::LANGUAGE_SYSTEM => 'Winter sale']],
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        $this->assertMissingPrivilege('content_layout:update');

        $stored = $this->reload($layoutId)->getLayout()[0]->property('label');
        static::assertNotNull($stored);
        static::assertEquals($map, $stored->jsonSerialize());
    }

    #[TestDox('refuses the persisted translate-element route to a layout editor without the translate privilege, without writing')]
    public function testTranslateIsForbiddenWithoutTheTranslatePrivilege(): void
    {
        $map = [Defaults::LANGUAGE_SYSTEM => 'Autumn sale'];
        $layoutId = $this->createLayout([$this->translatableElement('block-a', $map)]);
        $this->actAs(['content_layout:read', 'content_layout:update']);

        $this->request('translate-element', $layoutId, [
            'elementId' => 'block-a',
            'values' => ['label' => [Defaults::LANGUAGE_SYSTEM => 'Winter sale']],
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        $this->assertMissingPrivilege('content_layout:translate');

        $stored = $this->reload($layoutId)->getLayout()[0]->property('label');
        static::assertNotNull($stored);
        static::assertEquals($map, $stored->jsonSerialize());
    }

    #[TestDox('refuses the persisted translate-element route to a user holding only the translate privilege, naming the missing read privilege, without writing')]
    public function testTranslateIsForbiddenWithoutTheReadPrivilege(): void
    {
        $map = [Defaults::LANGUAGE_SYSTEM => 'Autumn sale'];
        $layoutId = $this->createLayout([$this->translatableElement('block-a', $map)]);
        $this->actAs(['content_layout:translate']);

        $this->request('translate-element', $layoutId, [
            'elementId' => 'block-a',
            'values' => ['label' => [Defaults::LANGUAGE_SYSTEM => 'Winter sale']],
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        $this->assertMissingPrivilege('content_layout:read');

        $stored = $this->reload($layoutId)->getLayout()[0]->property('label');
        static::assertNotNull($stored);
        static::assertEquals($map, $stored->jsonSerialize());
    }

    #[TestDox('refuses the persisted translate-element route to a user holding only the read privilege, naming the missing translate privilege, without writing')]
    public function testTranslateIsForbiddenToAReadOnlyUser(): void
    {
        $map = [Defaults::LANGUAGE_SYSTEM => 'Autumn sale'];
        $layoutId = $this->createLayout([$this->translatableElement('block-a', $map)]);
        $this->actAs(['content_layout:read']);

        $this->request('translate-element', $layoutId, [
            'elementId' => 'block-a',
            'values' => ['label' => [Defaults::LANGUAGE_SYSTEM => 'Winter sale']],
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        $this->assertMissingPrivilege('content_layout:translate');

        $stored = $this->reload($layoutId)->getLayout()[0]->property('label');
        static::assertNotNull($stored);
        static::assertEquals($map, $stored->jsonSerialize());
    }

    #[TestDox('commits a translation for a user holding the read and translate privileges without the update privilege and echoes the committed layout tree')]
    public function testTranslateCommitsForAUserHoldingTheReadAndTranslatePrivileges(): void
    {
        $layoutId = $this->createLayout([$this->translatableElement('block-a', [Defaults::LANGUAGE_SYSTEM => 'Autumn sale'])]);
        $map = [Defaults::LANGUAGE_SYSTEM => 'Autumn sale', $this->secondLanguageId() => 'Herbstschlussverkauf'];
        $this->actAs(['content_layout:read', 'content_layout:translate']);

        $body = $this->mutate('translate-element', $layoutId, [
            'elementId' => 'block-a',
            'values' => ['label' => $map],
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        static::assertSame(['block-a'], array_column($body['layout'], 'id'));
        static::assertEquals($map, $body['layout'][0]['properties']['label']);

        $stored = $this->reload($layoutId)->getLayout()[0]->property('label');
        static::assertNotNull($stored);
        static::assertEquals($map, $stored->jsonSerialize());
    }

    #[TestDox('rejects a persisted insert whose binding type does not match the inserted type with a 400, leaving the stored tree and updated_at untouched')]
    public function testInsertElementWithMismatchedBindingIsRejectedWithoutWriting(): void
    {
        $layoutId = $this->createLayout([$this->element('block-a', TestElementTypeLoader::RESOLVABLE)]);

        // bump updated_at with a successful op so the before/after comparison is a real timestamp, not null == null
        $this->mutate('insert-element', $layoutId, ['type' => TestElementTypeLoader::RESOLVABLE, 'expectedHeadRevisionId' => $this->live($layoutId)]);
        $before = $this->reload($layoutId)->getUpdatedAt();

        $this->request('insert-element', $layoutId, [
            'type' => 'Sw:Content:Text',
            'bindingSpecificationId' => 'core:Sw:Media:Image',
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);
        $response = $this->getBrowser()->getResponse();

        static::assertInstanceOf(\DateTimeInterface::class, $before);
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertContains(ContentSystemException::BINDING_TYPE_MISMATCH, array_column($body['errors'], 'code'));

        // the op throws before anything is written: the stored tree keeps the two elements from
        // the bump and its updated_at is unchanged, so the mismatched insert persisted nothing
        static::assertCount(2, $this->layoutIds($layoutId));
        static::assertEquals($before, $this->reload($layoutId)->getUpdatedAt());
    }

    #[TestDox('rejects a persisted insert whose type default is scoped by root sources that do not include the layout root source with a 400, leaving the stored tree and updated_at untouched')]
    public function testInsertElementWithScopedDefaultAndUnnamedRootSourceIsRejectedWithoutWriting(): void
    {
        // The core breadcrumb wires its `breadcrumb` key with values scoped over product and category only, and the
        // layout is bound to the "none" root source.
        $layoutId = $this->createLayout([$this->element('block-a', TestElementTypeLoader::RESOLVABLE)], 'none');

        // bump updated_at with a successful op so the before/after comparison is a real timestamp, not null == null
        $this->mutate('insert-element', $layoutId, ['type' => TestElementTypeLoader::RESOLVABLE, 'expectedHeadRevisionId' => $this->live($layoutId)]);
        $before = $this->reload($layoutId)->getUpdatedAt();
        $idsBefore = $this->layoutIds($layoutId);

        $this->request('insert-element', $layoutId, [
            'type' => 'Sw:Navigation:Breadcrumb',
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);
        $response = $this->getBrowser()->getResponse();

        static::assertInstanceOf(\DateTimeInterface::class, $before);
        static::assertCount(2, $idsBefore);
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame(ContentSystemException::BINDING_ROOT_SOURCE_NOT_SCOPED, $body['errors'][0]['code'] ?? null, (string) $response->getContent());

        // the op throws before anything is written: the stored tree keeps exactly the two elements
        // from the bump and its updated_at is unchanged, so the rejected insert persisted nothing
        static::assertSame($idsBefore, $this->layoutIds($layoutId));
        static::assertEquals($before, $this->reload($layoutId)->getUpdatedAt());
    }

    #[TestDox('rejects a persisted attach carrying an unknown style option via the DAL write\'s extra-fields violation, without ever reaching the diagnostics gate')]
    public function testAttachElementWithUnknownStyleOptionIsRejectedByDalConstraintNotDiagnostics(): void
    {
        $layoutId = $this->createLayout([$this->element('block-a', TestElementTypeLoader::RESOLVABLE)]);

        // StoredElementCodec::decodeStyle() is registry-free: an unknown style option rides through decode
        // verbatim (see Layout/Element/Style/AGENTS.md), so this element passes DraftLayoutDecoder::decodeOne()
        // unrejected and only meets a gate once PersistedLayoutMutator commits the mutated tree through the DAL.
        $incoming = $this->element('incoming', TestElementTypeLoader::RESOLVABLE);
        $incoming['style'] = ['definitely-not-a-style-option' => ['xs' => 'x']];

        $this->request('attach-element', $layoutId, [
            'element' => $incoming,
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $codes = array_column($body['errors'], 'code');
        $details = array_column($body['errors'], 'detail');

        // (A) rejection is named specifically as the style constraint's extra-fields violation (Symfony
        // Collection::allowExtraFields: false on Layout/Codec/StoredTreeConstraints::styleConstraints()),
        // not merely "some 400 happened".
        static::assertContains(Collection::NO_SUCH_FIELD_ERROR, $codes, (string) $response->getContent());
        static::assertContains('This field was not expected.', $details, (string) $response->getContent());

        // (B) the diagnostics gate never ran: no diagnostics report in the body at all, and specifically no
        // unknown_style_option violation anywhere in the error list — the precedence pin, not a duplicate of
        // the DAL-write-level rejection already covered by ElementStylePersistenceTest::testRejectsUnknownStyleOption.
        static::assertArrayNotHasKey('diagnostics', $body);
        static::assertNotContains(ViolationCode::UnknownStyleOption->value, $codes);

        // nothing was written: the attach never landed
        static::assertSame(['block-a'], $this->layoutIds($layoutId));
    }

    #[TestDox('rejects a persisted update-element-properties request that writes nothing and removes nothing with a 400 without writing')]
    public function testUpdatePropertiesRejectsAnEmptyRequest(): void
    {
        $layoutId = $this->createLayout([$this->element('block-a', TestElementTypeLoader::RESOLVABLE)]);

        $this->request('update-element-properties', $layoutId, [
            'elementId' => 'block-a',
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);
        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        static::assertStringContainsString('updateElementPropertiesEmpty', (string) $response->getContent());
        static::assertSame(['block-a'], $this->layoutIds($layoutId));
    }

    #[TestDox('rejects a non-array values map on the persisted update-element-properties with a 400 without writing')]
    public function testUpdatePropertiesRejectsNonArrayValues(): void
    {
        $layoutId = $this->createLayout([$this->element('block-a', TestElementTypeLoader::RESOLVABLE)]);

        $this->request('update-element-properties', $layoutId, [
            'elementId' => 'block-a',
            'values' => 'not-a-map',
            'removeKeys' => ['headline'],
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame(['This value should be of type array.'], array_column($body['errors'], 'detail'));
        static::assertSame(['block-a'], $this->layoutIds($layoutId));
    }

    #[TestDox('rejects an unknown request field on the persisted update-element-properties with a 400 and the unknownRequestField code without writing')]
    public function testUpdatePropertiesRejectsUnknownRequestField(): void
    {
        $layoutId = $this->createLayout([$this->element('block-a', TestElementTypeLoader::RESOLVABLE)]);

        $this->request('update-element-properties', $layoutId, [
            'elementId' => 'block-a',
            'removeKeys' => ['headline'],
            'expectedHeadRevisionId' => $this->live($layoutId),
            'entityType' => 'product',
        ]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertContains(ContentSystemException::UNKNOWN_REQUEST_FIELD, array_column($body['errors'], 'code'));
        // the reported field name, not just the code: a rejection naming any other field must fail here
        static::assertContains(
            'The request contains unknown field(s): entityType. This endpoint rejects fields it does not declare.',
            array_column($body['errors'], 'detail'),
        );
        static::assertSame(['block-a'], $this->layoutIds($layoutId));
    }

    #[TestDox('rejects a language map carrying a non-language key with the same mutationPropertyLanguageKeyInvalid code as the draft route, without writing')]
    public function testUpdatePropertiesRejectsANonLanguageMapKey(): void
    {
        $map = [Defaults::LANGUAGE_SYSTEM => 'Autumn sale'];
        $layoutId = $this->createLayout([$this->translatableElement('block-a', $map)]);

        // The op inside PersistedLayoutMutator raises this before the DAL constraint pass can answer with a
        // generic write-constraint violation, which is what keeps the two routes' codes shared.
        $this->request('update-element-properties', $layoutId, [
            'elementId' => 'block-a',
            'values' => ['label' => [Defaults::LANGUAGE_SYSTEM => 'Winter sale', 'de-DE' => 'Winterschlussverkauf']],
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertContains(ContentSystemException::MUTATION_PROPERTY_LANGUAGE_KEY_INVALID, array_column($body['errors'], 'code'));

        $stored = $this->reload($layoutId)->getLayout()[0]->property('label');
        static::assertNotNull($stored);
        static::assertEquals($map, $stored->jsonSerialize());
    }

    #[TestDox('rejects a persisted update that removes the anchor entry of a required translatable property without writing')]
    public function testUpdatePropertiesRejectsRemovingTheAnchorEntryOfARequiredTranslatableProperty(): void
    {
        $secondLanguageId = $this->secondLanguageId();
        $map = [Defaults::LANGUAGE_SYSTEM => 'Autumn sale', $secondLanguageId => 'Herbstschlussverkauf'];
        $layoutId = $this->createLayout([$this->translatableElement('block-a', $map)]);
        $this->bindCategory($layoutId);

        $this->request('update-element-properties', $layoutId, [
            'elementId' => 'block-a',
            'values' => ['label' => [$secondLanguageId => 'Herbstschlussverkauf']],
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertContains(ViolationCode::UnresolvedRequired->value, array_column($body['errors'], 'code'));

        $stored = $this->reload($layoutId)->getLayout()[0]->property('label');
        static::assertNotNull($stored);
        static::assertEquals($map, $stored->jsonSerialize());
    }

    #[TestDox('rejects a persisted update that removes a required translatable property key outright — the whole key, not the anchor entry of a map it keeps — without writing')]
    public function testUpdatePropertiesRejectsRemovingARequiredTranslatablePropertyKey(): void
    {
        $map = [Defaults::LANGUAGE_SYSTEM => 'Autumn sale', $this->secondLanguageId() => 'Herbstschlussverkauf'];
        $layoutId = $this->createLayout([$this->translatableElement('block-a', $map)]);
        $this->bindCategory($layoutId);

        // UpdateElementProperties is requiredness-blind: `label` is declared and primitive, so removeKeys drops it
        // and the op returns cleanly. The refusal comes one layer down, from ContentLayoutWriteValidator's
        // resolvability gate on the update() commit, where LayoutDiagnostics::hasStoredValue() reports the now
        // absent key as unresolved. Sw:Test:TranslatableRequired declares no default for `label`, so the
        // write-boundary LayoutDefaultSeeder refills nothing and the removal is a refusal, not a no-op.
        $this->request('update-element-properties', $layoutId, [
            'elementId' => 'block-a',
            'removeKeys' => ['label'],
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertContains(ViolationCode::UnresolvedRequired->value, array_column($body['errors'], 'code'));

        $stored = $this->reload($layoutId)->getLayout()[0]->property('label');
        static::assertNotNull($stored);
        static::assertEquals($map, $stored->jsonSerialize());
    }

    #[TestDox('rejects a persisted translate-element request with an empty values map with a 400 carrying the values count violation, without writing')]
    public function testTranslateRejectsEmptyValues(): void
    {
        $map = [Defaults::LANGUAGE_SYSTEM => 'Autumn sale'];
        $layoutId = $this->createLayout([$this->translatableElement('block-a', $map)]);

        $this->request('translate-element', $layoutId, [
            'elementId' => 'block-a',
            'values' => [],
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());

        // values carries the request's only Count constraint, so this message is the values violation
        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame(['This collection should contain 1 element or more.'], array_column($body['errors'], 'detail'));

        $stored = $this->reload($layoutId)->getLayout()[0]->property('label');
        static::assertNotNull($stored);
        static::assertEquals($map, $stored->jsonSerialize());
    }

    #[TestDox('rejects an unknown request field on the persisted translate-element with a 400 and the unknownRequestField code without writing')]
    public function testTranslateRejectsUnknownRequestField(): void
    {
        $map = [Defaults::LANGUAGE_SYSTEM => 'Autumn sale'];
        $layoutId = $this->createLayout([$this->translatableElement('block-a', $map)]);

        $this->request('translate-element', $layoutId, [
            'elementId' => 'block-a',
            'values' => ['label' => [Defaults::LANGUAGE_SYSTEM => 'Winter sale']],
            'expectedHeadRevisionId' => $this->live($layoutId),
            'entityType' => 'product',
        ]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertContains(ContentSystemException::UNKNOWN_REQUEST_FIELD, array_column($body['errors'], 'code'));
        // the reported field name, not just the code: a rejection naming any other field must fail here
        static::assertContains(
            'The request contains unknown field(s): entityType. This endpoint rejects fields it does not declare.',
            array_column($body['errors'], 'detail'),
        );

        $stored = $this->reload($layoutId)->getLayout()[0]->property('label');
        static::assertNotNull($stored);
        static::assertEquals($map, $stored->jsonSerialize());
    }

    #[TestDox('rejects a translation that drops the anchor entry of a required translatable property at the committing write gate, without writing')]
    public function testTranslateRejectsDroppingTheAnchorEntryOfARequiredTranslatableProperty(): void
    {
        $secondLanguageId = $this->secondLanguageId();
        $map = [Defaults::LANGUAGE_SYSTEM => 'Autumn sale', $secondLanguageId => 'Herbstschlussverkauf'];
        $layoutId = $this->createLayout([$this->translatableElement('block-a', $map)]);
        $this->bindCategory($layoutId);

        // TranslateElement accepts a map without the anchor entry; only ContentLayoutWriteValidator on the
        // system-scoped update() can refuse it, so this 400 proves the scope does not bypass that gate
        $this->request('translate-element', $layoutId, [
            'elementId' => 'block-a',
            'values' => ['label' => [$secondLanguageId => 'Herbstschlussverkauf']],
            'expectedHeadRevisionId' => $this->live($layoutId),
        ]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertContains(ViolationCode::UnresolvedRequired->value, array_column($body['errors'], 'code'));

        $stored = $this->reload($layoutId)->getLayout()[0]->property('label');
        static::assertNotNull($stored);
        static::assertEquals($map, $stored->jsonSerialize());
    }

    #[TestDox('appends a revision to the draft a mutation names and leaves the live layout alone')]
    public function testDraftInsertAppendsARevision(): void
    {
        $layoutId = $this->createLayout([$this->element('block-a', TestElementTypeLoader::RESOLVABLE)]);
        $draft = $this->revisions()->createDraft($layoutId, Context::createDefaultContext());

        $body = $this->mutate('insert-element', $layoutId, [
            'draftId' => $draft->id,
            'type' => TestElementTypeLoader::RESOLVABLE,
            'expectedHeadRevisionId' => $draft->head,
        ]);

        static::assertCount(2, $body['layout']);
        static::assertSame($draft->id, $body['draft']['id']);
        static::assertNotSame($draft->head, $body['draft']['headRevisionId']);
        static::assertSame($this->revisions()->getDraft($layoutId, $draft->id)['draft']->head, $body['draft']['headRevisionId']);
        static::assertArrayNotHasKey('revision', $body);
        static::assertCount(2, $this->revisions()->getDraft($layoutId, $draft->id)['layout']);
        static::assertSame(['block-a'], $this->layoutIds($layoutId));
    }

    #[TestDox('rejects a draft mutation against a stale head with a 409 and appends nothing')]
    public function testDraftMutationWithStaleHeadIs409(): void
    {
        $layoutId = $this->createLayout([$this->element('block-a', TestElementTypeLoader::RESOLVABLE)]);
        $draft = $this->revisions()->createDraft($layoutId, Context::createDefaultContext());
        $edited = $this->mutate('insert-element', $layoutId, ['draftId' => $draft->id, 'type' => TestElementTypeLoader::RESOLVABLE, 'expectedHeadRevisionId' => $draft->head]);

        $this->request('insert-element', $layoutId, ['draftId' => $draft->id, 'type' => TestElementTypeLoader::RESOLVABLE, 'expectedHeadRevisionId' => $draft->head]);

        $this->assertErrorCode(Response::HTTP_CONFLICT, ContentSystemException::LAYOUT_VERSION_CONFLICT);
        $stored = $this->revisions()->getDraft($layoutId, $draft->id);
        static::assertSame($edited['draft']['headRevisionId'], $stored['draft']->head);
        static::assertCount(2, $stored['layout']);
    }

    #[TestDox('rejects a mutation on an unknown draft with a 404')]
    public function testDraftMutationOnUnknownDraftIs404(): void
    {
        $layoutId = $this->createLayout([$this->element('block-a', TestElementTypeLoader::RESOLVABLE)]);

        $this->request('remove-element', $layoutId, ['draftId' => $this->ids->get('missing-draft'), 'elementId' => 'block-a', 'expectedHeadRevisionId' => $this->ids->get('head')]);

        $this->assertErrorCode(Response::HTTP_NOT_FOUND, ContentSystemException::CONTENT_LAYOUT_DRAFT_NOT_FOUND);
    }

    #[TestDox('keeps the translate ACL on a draft: a translator may translate it but not restructure it')]
    public function testDraftTranslateKeepsTheTranslateAcl(): void
    {
        $layoutId = $this->createLayout([$this->translatableElement('block-a', [Defaults::LANGUAGE_SYSTEM => 'Autumn sale'])]);
        $draft = $this->revisions()->createDraft($layoutId, Context::createDefaultContext());
        $this->actAs(['content_layout:read', 'content_layout:translate']);

        $body = $this->mutate('translate-element', $layoutId, [
            'draftId' => $draft->id,
            'elementId' => 'block-a',
            'values' => ['label' => [Defaults::LANGUAGE_SYSTEM => 'Winter sale']],
            'expectedHeadRevisionId' => $draft->head,
        ]);

        $this->request('remove-element', $layoutId, ['draftId' => $draft->id, 'elementId' => 'block-a', 'expectedHeadRevisionId' => $body['draft']['headRevisionId']]);

        $this->assertMissingPrivilege('content_layout:update');
    }

    /**
     * @param \Closure(string): string $requestedDraftId
     */
    #[DataProvider('invalidDraftIdProvider')]
    #[TestDox('rejects $_dataName with a 400 naming the invalid revision id instead of a missing draft, and appends nothing')]
    public function testInvalidDraftIdIsABadRequest(\Closure $requestedDraftId): void
    {
        $layoutId = $this->createLayout([$this->element('block-a', TestElementTypeLoader::RESOLVABLE)]);
        $draft = $this->revisions()->createDraft($layoutId, Context::createDefaultContext());

        $this->request('remove-element', $layoutId, ['draftId' => $requestedDraftId($draft->id), 'elementId' => 'block-a', 'expectedHeadRevisionId' => $draft->head]);

        $this->assertErrorCode(Response::HTTP_BAD_REQUEST, ContentSystemException::INVALID_REVISION_ID);
        static::assertSame($draft->head, $this->revisions()->getDraft($layoutId, $draft->id)['draft']->head);
    }

    /**
     * @return iterable<string, array{\Closure(string): string}>
     */
    public static function invalidDraftIdProvider(): iterable
    {
        yield 'a malformed draft id' => [static fn (string $draftId): string => 'not-a-uuid'];
        yield 'an upper-case draft id' => [strtoupper(...)];
    }

    /**
     * Replaces the default admin browser with one authenticated as a non-admin user holding exactly $privileges, so
     * every later request in the test runs through the route ACL.
     *
     * @param list<string> $privileges
     */
    private function actAs(array $privileges): void
    {
        $this->resetBrowser();
        $this->getBrowser(true, [], $privileges);
    }

    private function assertErrorCode(int $status, string $errorCode): void
    {
        $response = $this->getBrowser()->getResponse();
        static::assertSame($status, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame($errorCode, $body['errors'][0]['code']);
    }

    private function revisions(): LayoutRevisionService
    {
        return static::getContainer()->get(LayoutRevisionService::class);
    }

    private function assertMissingPrivilege(string $privilege): void
    {
        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(), (string) $response->getContent());

        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, $body['errors'][0]['code']);

        $detail = json_decode($body['errors'][0]['detail'], true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame([$privilege], $detail['missingPrivileges']);
    }

    /**
     * @param array<string, string> $label
     *
     * @return array<string, mixed>
     */
    private function translatableElement(string $id, array $label): array
    {
        return [
            'id' => $id,
            'component' => TestElementTypeLoader::TRANSLATABLE_REQUIRED,
            'properties' => ['label' => $label],
        ];
    }

    private function secondLanguageId(): string
    {
        $repository = $this->getContainer()->get('language.repository');
        static::assertInstanceOf(EntityRepository::class, $repository);

        $criteria = (new Criteria())
            ->addFilter(new NotFilter(NotFilter::CONNECTION_AND, [new EqualsFilter('id', Defaults::LANGUAGE_SYSTEM)]))
            ->setLimit(1);

        $id = $repository->searchIds($criteria, Context::createDefaultContext())->firstId();
        static::assertIsString($id, 'the base data carries a second language row beside the system language');

        return $id;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function mutate(string $action, string $layoutId, array $payload): array
    {
        $this->request($action, $layoutId, $payload);
        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function request(string $action, string $layoutId, array $payload): void
    {
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . $layoutId . '/' . $action, $payload);
    }

    /**
     * @param list<array<string, mixed>> $tree
     */
    private function createLayout(array $tree, string $rootSource = 'category'): string
    {
        $id = $this->ids->get('layout');
        $this->repository()->create([[
            'id' => $id,
            'name' => 'mutation-' . $id,
            'version' => '1.0.0',
            'rootSource' => $rootSource,
            'layout' => $tree,
        ]], Context::createDefaultContext());

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function parentWithDetachableKid(): array
    {
        $kid = ['id' => 'kid', 'component' => TestElementTypeLoader::DEFAULTED_PRIMITIVE, 'properties' => ['headline' => 'Kid headline']];
        $kid['slots'] = ['content' => [$this->element('grandkid', TestElementTypeLoader::RESOLVABLE)]];

        $parent = $this->element('parent', TestElementTypeLoader::RESOLVABLE);
        $parent['slots'] = ['content' => [$kid]];

        return $parent;
    }

    /**
     * @return array<string, mixed>
     */
    private function element(string $id, string $component): array
    {
        return ['id' => $id, 'component' => $component, 'properties' => []];
    }

    /**
     * @param list<array<string, mixed>> $cardContent
     *
     * @return array<string, mixed>
     */
    private function listing(array $cardContent): array
    {
        return [
            'id' => 'listing',
            'component' => 'Sw:Product:Listing',
            'properties' => ['navigationId' => '0188fa1b2c3d4e5f6a7b8c9d0e1f2a41'],
            'dataRequirements' => ['listing' => ['source' => 'product_listing', 'config' => ['property' => 'navigationId']]],
            'slots' => ['product-card' => $cardContent],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function image(string $id): array
    {
        return [
            'id' => $id,
            'component' => 'Sw:Media:Image',
            'properties' => ['mediaId' => '0188fa1b2c3d4e5f6a7b8c9d0e1f2a40'],
            'dataRequirements' => ['media' => ['key' => 'media', 'source' => 'entity', 'config' => ['entity' => 'media', 'property' => 'mediaId']]],
        ];
    }

    private function live(string $layoutId): string
    {
        return $this->revisions()->liveRevisionId($layoutId);
    }

    private function reload(string $layoutId): ContentLayoutEntity
    {
        $layout = $this->repository()->search(new Criteria([$layoutId]), Context::createDefaultContext())->getEntities()->first();
        static::assertInstanceOf(ContentLayoutEntity::class, $layout);

        return $layout;
    }

    /**
     * @return list<string>
     */
    private function layoutIds(string $layoutId): array
    {
        return array_map(static fn (StoredElement $element): string => $element->id, $this->reload($layoutId)->getLayout());
    }

    private function bindCategory(string $layoutId): void
    {
        $context = Context::createDefaultContext();
        $categoryId = $this->ids->get('category');

        $categoryRepository = $this->getContainer()->get('category.repository');
        static::assertInstanceOf(EntityRepository::class, $categoryRepository);
        $categoryRepository->create([['id' => $categoryId, 'name' => 'mutation-bound-category']], $context);

        $assignmentRepository = $this->getContainer()->get('category_content_layout.repository');
        static::assertInstanceOf(EntityRepository::class, $assignmentRepository);
        $assignmentRepository->create([['id' => $this->ids->get('assignment'), 'categoryId' => $categoryId, 'contentLayoutId' => $layoutId]], $context);
    }

    /**
     * @return EntityRepository<ContentLayoutCollection>
     */
    private function repository(): EntityRepository
    {
        $repository = $this->getContainer()->get('content_layout.repository');
        static::assertInstanceOf(EntityRepository::class, $repository);

        return $repository;
    }
}
