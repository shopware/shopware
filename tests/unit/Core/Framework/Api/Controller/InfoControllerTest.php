<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api\Controller;

use Opis\JsonSchema\Helper;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Flow\Api\FlowActionCollector;
use Shopware\Core\Content\Media\Event\MediaFileExtensionWhitelistEvent;
use Shopware\Core\Content\Media\Upload\MediaFileExtensionListProvider;
use Shopware\Core\Content\Product\SalesChannel\SalesChannelProductEntity;
use Shopware\Core\Framework\Api\ApiDefinition\DefinitionService;
use Shopware\Core\Framework\Api\Controller\InfoController;
use Shopware\Core\Framework\Api\Event\AdminInfoConfigEvent;
use Shopware\Core\Framework\Api\Route\ApiRouteInfoResolver;
use Shopware\Core\Framework\App\ActiveAppsLoader;
use Shopware\Core\Framework\App\Exception\ShopIdChangeSuggestedException;
use Shopware\Core\Framework\App\ShopId\FingerprintComparisonResult;
use Shopware\Core\Framework\App\ShopId\ShopId;
use Shopware\Core\Framework\App\ShopId\ShopIdProvider;
use Shopware\Core\Framework\App\Url\AppUrlVerifier;
use Shopware\Core\Framework\App\Url\VerificationState;
use Shopware\Core\Framework\App\Url\VerificationStatus;
use Shopware\Core\Framework\ContentSystem\Adapter\NoneSpecificationSource;
use Shopware\Core\Framework\ContentSystem\Adapter\RootSourceRegistry;
use Shopware\Core\Framework\ContentSystem\Api\DraftLayoutDecoder;
use Shopware\Core\Framework\ContentSystem\Binding\DefaultBindingRootSources;
use Shopware\Core\Framework\ContentSystem\Binding\Registry\AbstractContentSystemBindingSpecificationRegistry;
use Shopware\Core\Framework\ContentSystem\Binding\RootSourceConfigMap;
use Shopware\Core\Framework\ContentSystem\Binding\Specification\BindingSpecification;
use Shopware\Core\Framework\ContentSystem\Binding\Specification\LoaderBinding;
use Shopware\Core\Framework\ContentSystem\Hydration\DataContext\ContextType;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderProvider;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\Distribution\DistributionStrategy;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\Registry\AbstractContentSystemStyleOptionRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\Specification\StyleOptionSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\Specification\StyleOptionValueType;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Registry\AbstractContentSystemLayoutPresetRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Specification\ContentSystemLayoutPresetSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\ContentSystemElementTypeSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\CopilotSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotRepeatSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\StoredSchemaResolver;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingTokenParser;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingCandidate;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceReference;
use Shopware\Core\Framework\ContentSystem\Mapping\Registry\AbstractContentSystemMappingCandidateRegistry;
use Shopware\Core\Framework\ContentSystem\Resolution\ProvidedContext;
use Shopware\Core\Framework\ContentSystem\Schema\ContentSystemDataLoaderSchemaGenerator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Event\BusinessEventCollector;
use Shopware\Core\Framework\Increment\IncrementGatewayRegistry;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\Stats\Entity\MessageStatsEntity;
use Shopware\Core\Framework\MessageQueue\Stats\Entity\MessageStatsResponseEntity;
use Shopware\Core\Framework\MessageQueue\Stats\Entity\MessageTypeStatsCollection;
use Shopware\Core\Framework\MessageQueue\Stats\StatsService;
use Shopware\Core\Framework\Migration\MigrationInfo;
use Shopware\Core\Framework\Test\Store\StaticInAppPurchaseFactory;
use Shopware\Core\Framework\Test\TestCaseBase\EnvTestBehaviour;
use Shopware\Core\Framework\Update\Services\VersionHistory;
use Shopware\Core\Framework\Update\Services\VersionHistoryEntryType;
use Shopware\Core\PlatformRequest;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Stub\ContentSystem\ContentSystemElementTypeSpecificationBuilder;
use Shopware\Core\Test\Stub\Framework\Adapter\Storage\ArrayKeyValueStorage;
use Shopware\Core\Test\Stub\SystemConfigService\StaticSystemConfigService;
use Symfony\Bundle\FrameworkBundle\Routing\AttributeRouteControllerLoader;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(InfoController::class)]
class InfoControllerTest extends TestCase
{
    use EnvTestBehaviour;

    private ShopIdProvider&MockObject $shopIdProvider;

    private StatsService&Stub $statsService;

    private MigrationInfo&Stub $migrationInfo;

    private AppUrlVerifier&Stub $appUrlVerifier;

    private EventDispatcher $eventDispatcher;

    private VersionHistory $versionHistory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->versionHistory = new VersionHistory(new ArrayKeyValueStorage(), new MockClock('2026-11-04T10:00:00+00:00'), '6.6.9999999-dev');
        $this->versionHistory->record(VersionHistoryEntryType::INSTALL);
        $this->shopIdProvider = $this->createMock(ShopIdProvider::class);
        $this->statsService = static::createStub(StatsService::class);
        $this->migrationInfo = static::createStub(MigrationInfo::class);
        $this->appUrlVerifier = static::createStub(AppUrlVerifier::class);
        $this->eventDispatcher = new EventDispatcher();

        $shopId = ShopId::v2('shop-id');
        $this->shopIdProvider->method('getShopId')->willReturn($shopId);
    }

    #[TestDox('returns content system element types as JSON')]
    public function testContentSystemElementTypes(): void
    {
        $this->shopIdProvider->expects($this->never())->method('getShopId');

        $spec = $this->alertTypeSpecification(priority: 100, illustration: 'content-text', labelSnippet: 'plugin.alert.label');

        $registry = static::createStub(AbstractContentSystemElementTypeRegistry::class);
        $registry->method('all')->willReturn(['Sw:Alert' => $spec]);

        $controller = $this->createController(elementTypeRegistry: $registry);
        $response = $controller->getContentSystemElementTypes();

        static::assertSame(200, $response->getStatusCode());
        $content = $response->getContent();
        static::assertIsString($content);

        $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertArrayHasKey('types', $data);
        static::assertCount(1, $data['types']);
        static::assertSame('Sw:Alert', $data['types'][0]['name']);
        static::assertSame('core', $data['types'][0]['source']);
        static::assertSame(100, $data['types'][0]['priority']);
        static::assertSame('content-text', $data['types'][0]['illustration']);
        static::assertSame('Alert', $data['types'][0]['label']);
        static::assertSame('plugin.alert.label', $data['types'][0]['labelSnippet']);

        $this->assertMatchesResponseSchema('content-system-element-types', $content);
    }

    #[TestDox('includes the picker metadata of each layout preset, defaulting the fields a preset without them omits')]
    public function testContentSystemLayoutPresetsIncludesPickerMetadata(): void
    {
        $this->shopIdProvider->expects($this->never())->method('getShopId');

        $preset = new ContentSystemLayoutPresetSpecification(
            id: 'Sw:TextBlock',
            name: 'Text block',
            description: 'A text block.',
            icon: 'regular-align-left',
            payload: [],
            category: 'content',
            priority: 100,
            illustration: 'content-text',
            nameSnippet: 'plugin.preset.name',
            descriptionSnippet: 'plugin.preset.description',
        );
        $legacyPreset = new ContentSystemLayoutPresetSpecification('Sw:Legacy', 'Legacy', null, null, []);
        $registry = static::createStub(AbstractContentSystemLayoutPresetRegistry::class);
        $registry->method('all')->willReturn(['Sw:TextBlock' => $preset, 'Sw:Legacy' => $legacyPreset]);

        $response = $this->createController(layoutPresetRegistry: $registry)->getContentSystemLayoutPresets();

        static::assertSame(200, $response->getStatusCode());
        $content = $response->getContent();
        static::assertIsString($content);
        $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame('content', $data['presets'][0]['category']);
        static::assertSame(100, $data['presets'][0]['priority']);
        static::assertSame('content-text', $data['presets'][0]['illustration']);
        static::assertSame('Text block', $data['presets'][0]['name']);
        static::assertSame('plugin.preset.name', $data['presets'][0]['nameSnippet']);
        static::assertSame('plugin.preset.description', $data['presets'][0]['descriptionSnippet']);
        static::assertArrayNotHasKey('nameSnippet', $data['presets'][1]);
        static::assertNull($data['presets'][1]['category']);
        static::assertSame(0, $data['presets'][1]['priority']);
        static::assertNull($data['presets'][1]['illustration']);

        $this->assertMatchesResponseSchema('content-system-layout-presets', $content);
    }

    #[TestDox('publishes on every element type the root sources its default binding resolves on, null when unrestricted')]
    public function testContentSystemElementTypesCarriesDefaultBindingRootSources(): void
    {
        $this->shopIdProvider->expects($this->never())->method('getShopId');

        $elementTypeRegistry = static::createStub(AbstractContentSystemElementTypeRegistry::class);
        $elementTypeRegistry->method('all')->willReturn([
            'Test:Breadcrumb' => ContentSystemElementTypeSpecificationBuilder::create('Test:Breadcrumb')->build(),
            'Sw:Alert' => $this->alertTypeSpecification(),
        ]);

        $controller = $this->createController(
            elementTypeRegistry: $elementTypeRegistry,
            defaultBindingRootSources: $this->defaultBindingRootSourcesRestricting('Test:Breadcrumb'),
        );
        $content = $controller->getContentSystemElementTypes()->getContent();
        static::assertIsString($content);

        $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame(['category', 'product'], $data['types'][0]['defaultBindingRootSources']);
        static::assertArrayHasKey('defaultBindingRootSources', $data['types'][1]);
        static::assertNull($data['types'][1]['defaultBindingRootSources']);

        $this->assertMatchesResponseSchema('content-system-element-types', $content);
    }

    #[TestDox('publishes on every layout preset the root sources the default bindings of its decoded elements resolve on')]
    public function testContentSystemLayoutPresetsCarryDefaultBindingRootSources(): void
    {
        $this->shopIdProvider->expects($this->never())->method('getShopId');

        $restrictedPayload = [['id' => 'restricted-root']];
        $unrestrictedPayload = [['id' => 'unrestricted-root']];
        $presetRegistry = static::createStub(AbstractContentSystemLayoutPresetRegistry::class);
        $presetRegistry->method('all')->willReturn([
            'Test:Restricted' => new ContentSystemLayoutPresetSpecification('Test:Restricted', 'Restricted', null, null, $restrictedPayload),
            'Test:Unrestricted' => new ContentSystemLayoutPresetSpecification('Test:Unrestricted', 'Unrestricted', null, null, $unrestrictedPayload),
        ]);

        $decoder = static::createStub(DraftLayoutDecoder::class);
        $decoder->method('decode')->willReturnMap([
            [$restrictedPayload, [new StoredElement('root', 'Sw:Alert', slots: ['content' => [new StoredElement('child', 'Test:Breadcrumb')]])]],
            [$unrestrictedPayload, [new StoredElement('root', 'Sw:Alert')]],
        ]);

        $content = $this->createController(
            layoutPresetRegistry: $presetRegistry,
            defaultBindingRootSources: $this->defaultBindingRootSourcesRestricting('Test:Breadcrumb'),
            draftLayoutDecoder: $decoder,
        )->getContentSystemLayoutPresets()->getContent();
        static::assertIsString($content);

        $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame([
            'id' => 'Test:Restricted',
            'name' => 'Restricted',
            'description' => null,
            'icon' => null,
            'illustration' => null,
            'category' => null,
            'priority' => 0,
            'payload' => $restrictedPayload,
            'defaultBindingRootSources' => ['category', 'product'],
        ], $data['presets'][0]);
        static::assertArrayHasKey('defaultBindingRootSources', $data['presets'][1]);
        static::assertNull($data['presets'][1]['defaultBindingRootSources']);

        $this->assertMatchesResponseSchema('content-system-layout-presets', $content);
    }

    #[TestDox('returns content system entity types as JSON')]
    public function testContentSystemEntityTypes(): void
    {
        $this->shopIdProvider->expects($this->never())->method('getShopId');

        $expected = ['entityTypes' => ['product', 'category', 'landing_page']];

        $rootSourceRegistry = static::createStub(RootSourceRegistry::class);
        $rootSourceRegistry->method('entityRootSources')->willReturn(['product', 'category', 'landing_page']);

        $controller = $this->createController(rootSourceRegistry: $rootSourceRegistry);
        $response = $controller->contentSystemEntityTypes();

        static::assertSame(200, $response->getStatusCode());
        $content = $response->getContent();
        static::assertIsString($content);
        static::assertSame($expected, json_decode($content, true, 512, \JSON_THROW_ON_ERROR));
    }

    #[TestDox('returns the mapping catalogue of every known root source, keyed by root source')]
    public function testContentSystemMappingCandidates(): void
    {
        $this->shopIdProvider->expects($this->never())->method('getShopId');

        $rootSourceRegistry = static::createStub(RootSourceRegistry::class);
        $rootSourceRegistry->method('knownRootSources')->willReturn(['category', 'none']);

        $mappingCandidateRegistry = static::createStub(AbstractContentSystemMappingCandidateRegistry::class);
        $mappingCandidateRegistry->method('forRootSource')->willReturnMap([
            ['category', [
                'category.name' => new MappingCandidate(
                    path: 'category.name',
                    label: 'sw-experience-studio.mapping.category.name.label',
                    description: 'sw-experience-studio.mapping.category.name.description',
                    group: 'basic',
                    valueType: 'string',
                ),
            ]],
            ['none', []],
        ]);

        $controller = $this->createController(
            rootSourceRegistry: $rootSourceRegistry,
            mappingCandidateRegistry: $mappingCandidateRegistry,
        );
        $response = $controller->contentSystemMappingCandidates();

        static::assertSame(200, $response->getStatusCode());
        $content = $response->getContent();
        static::assertIsString($content);

        static::assertSame([
            'mappingCandidates' => [
                // The catalogue serializes as a list per source: the path is the entry's own field, so the
                // client never has to read it off an object key.
                'category' => [[
                    'path' => 'category.name',
                    'source' => [
                        'type' => 'root',
                        'id' => 'category',
                        'path' => 'name',
                    ],
                    'label' => 'sw-experience-studio.mapping.category.name.label',
                    'description' => 'sw-experience-studio.mapping.category.name.description',
                    'group' => 'basic',
                    'valueType' => 'string',
                    'compatibleTypes' => ['string'],
                    'inlineMappable' => true,
                    'contextType' => 'single',
                    'labelTranslations' => [],
                    'descriptionTranslations' => [],
                    'canonicalToken' => '{{map:category.name}}',
                    'canonicalItemToken' => '{{map:item@category.name}}',
                ]],
                // Present but empty, so a client never has to tell "offers nothing" apart from "unknown".
                'none' => [],
            ],
        ], json_decode($content, true, 512, \JSON_THROW_ON_ERROR));
    }

    #[TestDox('adds an entry for every item source a repeated slot declares, once per source')]
    public function testContentSystemMappingCandidatesIncludeDeclaredItemSources(): void
    {
        $this->shopIdProvider->expects($this->never())->method('getShopId');

        $rootSourceRegistry = static::createStub(RootSourceRegistry::class);
        $rootSourceRegistry->method('knownRootSources')->willReturn(['category', 'product']);

        $elementTypeRegistry = static::createStub(AbstractContentSystemElementTypeRegistry::class);
        $elementTypeRegistry->method('all')->willReturn([
            'Sw:Product:Listing' => $this->repeatingType('Sw:Product:Listing', [
                new SlotSpecification('pagination', null, [], ''),
                new SlotSpecification('product-card', null, [], '', repeat: new SlotRepeatSpecification('listing', 'product')),
            ]),
            'Sw:Review:List' => $this->repeatingType('Sw:Review:List', [
                new SlotSpecification('review', null, [], '', repeat: new SlotRepeatSpecification('reviews', 'review')),
            ]),
        ]);

        $mappingCandidateRegistry = static::createStub(AbstractContentSystemMappingCandidateRegistry::class);
        $mappingCandidateRegistry->method('forRootSource')->willReturnCallback(
            static fn (string $source): array => $source === 'review' ? [
                'review.title' => new MappingCandidate(
                    path: 'review.title',
                    label: 'review title',
                    description: '',
                    group: 'basic',
                    valueType: 'string',
                ),
            ] : []
        );

        $response = $this->createController(
            elementTypeRegistry: $elementTypeRegistry,
            rootSourceRegistry: $rootSourceRegistry,
            mappingCandidateRegistry: $mappingCandidateRegistry,
        )->contentSystemMappingCandidates();

        $content = $response->getContent();
        static::assertIsString($content);
        $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);

        static::assertSame(['category', 'product', 'review'], array_keys($data['mappingCandidates']));
        static::assertSame(['review.title'], array_column($data['mappingCandidates']['review'], 'path'));
    }

    public function testPathlessTypedCandidateHasNoInlineTokenInCatalogue(): void
    {
        $this->shopIdProvider->expects($this->never())->method('getShopId');

        $rootSourceRegistry = static::createStub(RootSourceRegistry::class);
        $rootSourceRegistry->method('knownRootSources')->willReturn(['category']);

        $candidate = new MappingCandidate(
            path: 'context:example',
            label: 'Example',
            description: '',
            group: 'basic',
            valueType: 'string',
            source: new MappingSourceReference('context', 'example'),
        );

        $mappingCandidateRegistry = static::createStub(AbstractContentSystemMappingCandidateRegistry::class);
        $mappingCandidateRegistry->method('forRootSource')->willReturn(['context:example' => $candidate]);

        $response = $this->createController(
            rootSourceRegistry: $rootSourceRegistry,
            mappingCandidateRegistry: $mappingCandidateRegistry,
        )->contentSystemMappingCandidates();

        $content = $response->getContent();
        static::assertIsString($content);
        $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        $catalogueCandidate = $data['mappingCandidates']['category'][0];

        static::assertSame('context:example', $catalogueCandidate['path']);
        static::assertFalse($catalogueCandidate['inlineMappable']);
        static::assertArrayHasKey('canonicalToken', $catalogueCandidate);
        static::assertNull($catalogueCandidate['canonicalToken']);
        static::assertArrayHasKey('canonicalItemToken', $catalogueCandidate);
        static::assertNull($catalogueCandidate['canonicalItemToken']);
    }

    #[TestDox('returns one root-source entry per known root source, in order, with its kind and provided context')]
    public function testContentSystemRootSources(): void
    {
        $this->shopIdProvider->expects($this->never())->method('getShopId');

        $rootSourceRegistry = static::createStub(RootSourceRegistry::class);
        $rootSourceRegistry->method('knownRootSources')->willReturn(['product', 'none']);
        $rootSourceRegistry->method('entityRootSources')->willReturn(['product']);
        $rootSourceRegistry->method('resolve')->willReturnCallback(
            static fn (string $rootSource): array => $rootSource === 'product' ? [new ProvidedContext(
                contextKey: 'product',
                fqcn: SalesChannelProductEntity::class,
                contextType: ContextType::Single,
                providerElementId: null,
                distribution: DistributionStrategy::Broadcast,
                path: null,
                root: true,
            )] : []
        );

        $controller = $this->createController(rootSourceRegistry: $rootSourceRegistry);
        $response = $controller->contentSystemRootSources(Context::createDefaultContext());

        static::assertSame(200, $response->getStatusCode());
        $content = $response->getContent();
        static::assertIsString($content);

        static::assertSame([
            'rootSources' => [
                [
                    'id' => 'product',
                    'kind' => 'entity',
                    'providedContext' => [[
                        'contextKey' => 'product',
                        'fqcn' => SalesChannelProductEntity::class,
                        'contextType' => 'single',
                        'distribution' => 'broadcast',
                    ]],
                ],
                [
                    'id' => 'none',
                    'kind' => 'none',
                    'providedContext' => [],
                ],
            ],
        ], json_decode($content, true, 512, \JSON_THROW_ON_ERROR));
    }

    #[TestDox('returns the registered style options keyed by wire name with their derived schema')]
    public function testContentSystemStyleOptionsReturnsRegisteredOptionsKeyedByWireName(): void
    {
        $this->shopIdProvider->expects($this->never())->method('getShopId');

        $registry = static::createStub(AbstractContentSystemStyleOptionRegistry::class);
        $registry->method('allResolved')->willReturn(['col-span' => $this->styleOption()]);

        $controller = $this->createController(styleOptionRegistry: $registry);
        $response = $controller->getContentSystemStyleOptions();

        static::assertSame(200, $response->getStatusCode());
        $content = $response->getContent();
        static::assertIsString($content);

        $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame([
            'col-span' => [
                'type' => 'integer',
                'enum' => null,
                'range' => ['min' => 1, 'max' => 12],
                'maxLength' => null,
                'default' => null,
                'breakpointAware' => true,
                'adminUI' => null,
            ],
        ], $data['styleOptions']);
    }

    #[DataProvider('aclProtectedRouteProvider')]
    public function testRouteRequiresMessageQueueStatsReadPrivilege(string $routeName): void
    {
        $this->shopIdProvider->expects($this->never())->method('getShopId');

        $route = (new AttributeRouteControllerLoader())->load(InfoController::class)->get($routeName);

        static::assertNotNull($route, \sprintf('Route "%s" is not defined on %s', $routeName, InfoController::class));
        static::assertSame(['message_queue_stats:read'], $route->getDefault(PlatformRequest::ATTRIBUTE_ACL));
    }

    #[TestDox('returns current shop id when shop id fingerprints have changed')]
    public function testReturnsCurrentShopIdIfShopIdFingerprintsHaveChanged(): void
    {
        $this->shopIdProvider
            ->expects($this->atLeastOnce())
            ->method('getShopId')
            ->willThrowException(new ShopIdChangeSuggestedException(ShopId::v2('current-shop-id'), new FingerprintComparisonResult([], [], 75)));

        $content = $this->createController()->config(Context::createDefaultContext(), Request::create('http://localhost'))->getContent();
        static::assertIsString($content);

        $data = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        static::assertArrayHasKey('shopId', $data);
        static::assertSame('current-shop-id', $data['shopId']);
    }

    #[TestDox('folds the registered binding specifications into the matching element type entry, keyed by source-qualified id')]
    public function testContentSystemElementTypesFoldsInBindingSpecifications(): void
    {
        $this->shopIdProvider->expects($this->never())->method('getShopId');

        $imageSpec = new ContentSystemElementTypeSpecification(
            name: 'Sw:Media:Image',
            label: 'Image',
            description: 'Image component',
            icon: null,
            category: null,
            copilot: new CopilotSpecification('Image summary', []),
            properties: [],
            slots: [],
            source: 'core',
        );
        $alertSpec = $this->alertTypeSpecification();

        $elementTypeRegistry = static::createStub(AbstractContentSystemElementTypeRegistry::class);
        $elementTypeRegistry->method('all')->willReturn(['Sw:Media:Image' => $imageSpec, 'Sw:Alert' => $alertSpec]);

        $bindingSpecificationRegistry = static::createStub(AbstractContentSystemBindingSpecificationRegistry::class);
        $bindingSpecificationRegistry->method('all')->willReturn(['core:media-picker' => $this->bindingSpecification('Sw:Media:Image')]);

        $controller = $this->createController(elementTypeRegistry: $elementTypeRegistry, bindingSpecificationRegistry: $bindingSpecificationRegistry);
        $response = $controller->getContentSystemElementTypes();

        $content = $response->getContent();
        static::assertIsString($content);

        $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        $typesByName = [];
        foreach ($data['types'] as $type) {
            $typesByName[$type['name']] = $type;
        }

        static::assertSame([
            'core:media-picker' => [
                'id' => 'media-picker',
                'type' => 'Sw:Media:Image',
                'label' => 'Media Picker',
                'default' => false,
                'resolves' => [],
                'inputs' => [],
            ],
        ], $typesByName['Sw:Media:Image']['bindingSpecifications']);
        // A type with no applicable specification carries an empty map, not the Image entry's specifications.
        static::assertSame([], $typesByName['Sw:Alert']['bindingSpecifications']);
    }

    #[TestDox('folds the resolved storage schema into each element type entry, keyed by stored key')]
    public function testContentSystemElementTypesFoldsInStorageSchema(): void
    {
        $this->shopIdProvider->expects($this->never())->method('getShopId');

        $textSpec = ContentSystemElementTypeSpecificationBuilder::create('Sw:Content:Text')
            ->primitive('text', 'string', default: '<p>Lorem ipsum</p>')
            ->build();
        $alertSpec = $this->alertTypeSpecification();

        $elementTypeRegistry = static::createStub(AbstractContentSystemElementTypeRegistry::class);
        $elementTypeRegistry->method('all')->willReturn(['Sw:Content:Text' => $textSpec, 'Sw:Alert' => $alertSpec]);

        $controller = $this->createController(elementTypeRegistry: $elementTypeRegistry);
        $response = $controller->getContentSystemElementTypes();

        $content = $response->getContent();
        static::assertIsString($content);

        $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        $typesByName = [];
        foreach ($data['types'] as $type) {
            $typesByName[$type['name']] = $type;
        }

        static::assertSame([
            'text' => ['kind' => 'property', 'type' => 'string', 'required' => false, 'default' => '<p>Lorem ipsum</p>'],
        ], $typesByName['Sw:Content:Text']['storageSchema']);
        // A type that stores nothing carries an empty map, not the Text entry's storage schema.
        static::assertSame([], $typesByName['Sw:Alert']['storageSchema']);
    }

    #[TestDox('folds the registered style options into the element types response')]
    public function testContentSystemElementTypesFoldsInStyleOptions(): void
    {
        $this->shopIdProvider->expects($this->never())->method('getShopId');

        $styleOptionRegistry = static::createStub(AbstractContentSystemStyleOptionRegistry::class);
        $styleOptionRegistry->method('allResolved')->willReturn(['col-span' => $this->styleOption()]);

        $controller = $this->createController(styleOptionRegistry: $styleOptionRegistry);
        $response = $controller->getContentSystemElementTypes();

        $content = $response->getContent();
        static::assertIsString($content);

        $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertArrayHasKey('styleOptions', $data);
        // The folded section must carry the derived toSchema() shape, not raw option values
        static::assertSame('integer', $data['styleOptions']['col-span']['type']);
        static::assertSame(['min' => 1, 'max' => 12], $data['styleOptions']['col-span']['range']);
        static::assertTrue($data['styleOptions']['col-span']['breakpointAware']);
    }

    #[TestDox('preserves floating-point precision in message stats response')]
    public function testMessageStatsPreservesFloatingPointPrecision(): void
    {
        $this->shopIdProvider->expects($this->never())->method('getShopId');

        $this->statsService->method('getStats')->willReturn(
            new MessageStatsResponseEntity(
                true,
                new MessageStatsEntity(1, new \DateTime('2024-01-15 10:00:00'), 1.00, new MessageTypeStatsCollection())
            )
        );
        $content = $this->createController()->messageStats()->getContent();
        static::assertIsString($content);

        $data = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        static::assertIsArray($data);
        static::assertArrayHasKey('stats', $data);
        static::assertArrayHasKey('averageTimeInQueue', $data['stats']);

        // Check that the floating point precision is preserved for zero-padded decimal values
        static::assertSame(1.00, $data['stats']['averageTimeInQueue']);
    }

    #[TestDox('returns the complete admin config payload with all expected keys and values')]
    public function testConfig(): void
    {
        $this->shopIdProvider->expects($this->atLeastOnce())->method('getShopId');

        $this->setEnvVars([
            'APP_URL' => 'https://app.url',
        ]);

        $content = $this->createController()->config(Context::createDefaultContext(), Request::create('http://localhost'))->getContent();
        static::assertIsString($content);

        $data = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        static::assertIsArray($data);
        static::assertArrayHasKey('version', $data);
        static::assertSame('6.6.9999999-dev', $data['version']);
        static::assertArrayHasKey('versionRevision', $data);
        static::assertSame('PHPUnit', $data['versionRevision']);
        static::assertArrayHasKey('adminWorker', $data);
        static::assertArrayHasKey('shopId', $data);
        static::assertSame('shop-id', $data['shopId']);
        static::assertArrayHasKey('appUrl', $data);
        static::assertSame('https://app.url', $data['appUrl']);

        $workerConfig = $data['adminWorker'];
        static::assertArrayHasKey('enableAdminWorker', $workerConfig);
        static::assertTrue($workerConfig['enableAdminWorker']);
        static::assertArrayHasKey('enableNotificationWorker', $workerConfig);
        static::assertTrue($workerConfig['enableNotificationWorker']);
        static::assertArrayHasKey('transports', $workerConfig);
        static::assertIsArray($workerConfig['transports']);
        static::assertCount(1, $workerConfig['transports']);
        static::assertSame('slow', $workerConfig['transports'][0]);

        static::assertArrayHasKey('settings', $data);
        $settings = $data['settings'];
        static::assertIsArray($settings);
        static::assertArrayHasKey('enableUrlFeature', $settings);
        static::assertTrue($settings['enableUrlFeature']);
        static::assertArrayHasKey('appUrlReachable', $settings);
        static::assertFalse($settings['appUrlReachable']);
        static::assertArrayHasKey('appsRequireAppUrl', $settings);
        static::assertFalse($settings['appsRequireAppUrl']);
        static::assertArrayHasKey('firstMigrationDate', $settings);
        static::assertNull($settings['firstMigrationDate']);
        static::assertArrayHasKey('private_allowed_extensions', $settings);
        static::assertSame(['pdf', 'epub'], $settings['private_allowed_extensions']);
        static::assertArrayHasKey('private_allowed_mime_types_by_extension', $settings);
        static::assertIsArray($settings['private_allowed_mime_types_by_extension']);
        static::assertContains('application/pdf', $settings['private_allowed_mime_types_by_extension']['pdf']);
        static::assertSame(['application/epub+zip'], $settings['private_allowed_mime_types_by_extension']['epub']);
        static::assertArrayHasKey('enableHtmlSanitizer', $settings);
        static::assertTrue($settings['enableHtmlSanitizer']);
        static::assertArrayHasKey('minSearchTermLength', $settings);
        static::assertSame(2, $settings['minSearchTermLength']);
        static::assertArrayHasKey('hideUpdateModule', $settings);
        static::assertFalse($settings['hideUpdateModule']);

        static::assertArrayHasKey('inAppPurchases', $data);
        $inAppPurchases = $data['inAppPurchases'];
        static::assertIsArray($inAppPurchases);
        static::assertCount(1, $inAppPurchases);
        static::assertArrayHasKey('SwagApp', $inAppPurchases);
        static::assertSame(['SwagApp_premium'], $inAppPurchases['SwagApp']);

        static::assertSame([
            ['version' => '6.6.9999999-dev', 'recordedAt' => '2026-11-04T10:00:00+00:00', 'type' => 'install'],
        ], $data['versionHistory']);
    }

    public function testConfigExtension(): void
    {
        $this->shopIdProvider->expects($this->atLeastOnce())->method('getShopId');

        $this->eventDispatcher->addListener(AdminInfoConfigEvent::class, static function (AdminInfoConfigEvent $event): void {
            $event->addConfig('foo', 'bar');
        });

        $content = $this->createController()->config(Context::createDefaultContext(), Request::create('http://localhost'))->getContent();
        static::assertIsString($content);

        $data = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        static::assertIsArray($data);
        static::assertArrayHasKey('foo', $data);
        static::assertSame('bar', $data['foo']);
    }

    #[DisabledFeatures(['WEBHOOKS_REWORK'])]
    public function testConfigHidesWebhookTransportWhenWebhookReworkIsInactive(): void
    {
        $this->shopIdProvider->expects($this->atLeastOnce())->method('getShopId');

        $content = $this->createController(['webhook', 'async', 'low_priority'])
            ->config(Context::createDefaultContext(), Request::create('http://localhost'))
            ->getContent();
        static::assertIsString($content);

        $data = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);

        static::assertSame(['async', 'low_priority'], $data['adminWorker']['transports']);
    }

    public function testConfigKeepsWebhookTransportWhenWebhookReworkIsActive(): void
    {
        $this->shopIdProvider->expects($this->atLeastOnce())->method('getShopId');

        $content = $this->createController(['webhook', 'async', 'low_priority'])
            ->config(Context::createDefaultContext(), Request::create('http://localhost'))
            ->getContent();
        static::assertIsString($content);

        $data = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);

        static::assertSame(['webhook', 'async', 'low_priority'], $data['adminWorker']['transports']);
    }

    #[DataProvider('returnsFirstMigrationDateProvider')]
    #[TestDox('returns first migration date as $_dataName')]
    public function testConfigReturnsFirstMigrationDate(?string $migrationDate, mixed $expected): void
    {
        $this->shopIdProvider->expects($this->atLeastOnce())->method('getShopId');
        $this->migrationInfo->method('getFirstMigrationDate')->willReturn($migrationDate);

        $data = $this->getConfigData();

        static::assertSame($expected, $data['settings']['firstMigrationDate']);
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    #[TestDox('includes queue stats worker flag when legacy feature is inactive')]
    public function testConfigIncludesQueueStatsWorkerWhenLegacyFlagInactive(): void
    {
        $this->shopIdProvider->expects($this->atLeastOnce())->method('getShopId');

        $data = $this->getConfigData();

        static::assertTrue($data['adminWorker']['enableQueueStatsWorker']);
    }

    #[TestDox('returns disabled message stats when stats service is not enabled')]
    public function testMessageStatsReturnsDisabledWhenNotEnabled(): void
    {
        $this->shopIdProvider->expects($this->never())->method('getShopId');

        $this->statsService->method('getStats')->willReturn(
            new MessageStatsResponseEntity(enabled: false)
        );

        $content = $this->createController()->messageStats()->getContent();
        static::assertIsString($content);

        $data = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        static::assertFalse($data['enabled']);
        static::assertNull($data['stats']);
    }

    #[TestDox('returns empty types array when no element types are registered')]
    public function testContentSystemElementTypesReturnsEmptyWhenNoTypesRegistered(): void
    {
        $this->shopIdProvider->expects($this->never())->method('getShopId');

        $registry = static::createStub(AbstractContentSystemElementTypeRegistry::class);
        $registry->method('all')->willReturn([]);

        $controller = $this->createController(elementTypeRegistry: $registry);
        $response = $controller->getContentSystemElementTypes();

        $content = $response->getContent();
        static::assertIsString($content);

        $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame([], $data['types']);
    }

    #[TestDox('encodes the folded per-type binding specification set as a JSON object when the type has none')]
    public function testContentSystemElementTypesEncodesEmptyBindingSpecificationsAsObject(): void
    {
        $this->shopIdProvider->expects($this->never())->method('getShopId');

        $spec = $this->alertTypeSpecification();

        $elementTypeRegistry = static::createStub(AbstractContentSystemElementTypeRegistry::class);
        $elementTypeRegistry->method('all')->willReturn(['Sw:Alert' => $spec]);

        $controller = $this->createController(elementTypeRegistry: $elementTypeRegistry);
        $response = $controller->getContentSystemElementTypes();

        $content = $response->getContent();
        static::assertIsString($content);
        // Assert the raw encoding: json_decode would erase the {} vs [] distinction
        static::assertStringContainsString('"bindingSpecifications":{}', $content);
    }

    #[TestDox('encodes the folded per-type storage schema as a JSON object when the type stores nothing')]
    public function testContentSystemElementTypesEncodesEmptyStorageSchemaAsObject(): void
    {
        $this->shopIdProvider->expects($this->never())->method('getShopId');

        $spec = $this->alertTypeSpecification();

        $elementTypeRegistry = static::createStub(AbstractContentSystemElementTypeRegistry::class);
        $elementTypeRegistry->method('all')->willReturn(['Sw:Alert' => $spec]);

        $controller = $this->createController(elementTypeRegistry: $elementTypeRegistry);
        $response = $controller->getContentSystemElementTypes();

        $content = $response->getContent();
        static::assertIsString($content);
        // Assert the raw encoding: json_decode would erase the {} vs [] distinction
        static::assertStringContainsString('"storageSchema":{}', $content);
    }

    #[TestDox('encodes the folded empty style option set as a JSON object on the element types response')]
    public function testContentSystemElementTypesEncodesEmptyStyleOptionsAsObject(): void
    {
        $this->shopIdProvider->expects($this->never())->method('getShopId');

        $registry = static::createStub(AbstractContentSystemStyleOptionRegistry::class);
        $registry->method('allResolved')->willReturn([]);

        $controller = $this->createController(styleOptionRegistry: $registry);
        $response = $controller->getContentSystemElementTypes();

        $content = $response->getContent();
        static::assertIsString($content);
        // Assert the raw encoding: json_decode would erase the {} vs [] distinction
        static::assertStringContainsString('"styleOptions":{}', $content);
    }

    #[TestDox('encodes an empty style option set as a JSON object, not an array')]
    public function testContentSystemStyleOptionsEncodesEmptySetAsObject(): void
    {
        $this->shopIdProvider->expects($this->never())->method('getShopId');

        $registry = static::createStub(AbstractContentSystemStyleOptionRegistry::class);
        $registry->method('allResolved')->willReturn([]);

        $controller = $this->createController(styleOptionRegistry: $registry);
        $response = $controller->getContentSystemStyleOptions();

        $content = $response->getContent();
        static::assertIsString($content);
        // Assert the raw encoding: json_decode would erase the {} vs [] distinction
        static::assertStringContainsString('"styleOptions":{}', $content);
    }

    public function testConfigReportsTheStatusCodeOfAFailedAppUrlCheck(): void
    {
        $this->shopIdProvider->expects($this->atLeastOnce())->method('getShopId');

        $this->appUrlVerifier->method('verifyForAdministration')->willReturn(false);
        $this->appUrlVerifier->method('getCurrentState')->willReturn(
            new VerificationState('https://app.url', VerificationStatus::HARD_FAIL, 1, new \DateTimeImmutable(), 'blocked', 403),
        );

        $content = $this->createController()->config(Context::createDefaultContext(), Request::create('http://localhost'))->getContent();
        static::assertIsString($content);

        $data = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);

        static::assertFalse($data['settings']['appUrlReachable']);
        static::assertSame(403, $data['settings']['appUrlStatusCode']);
    }

    public function testConfigReportsNoStatusCodeWhenTheAppUrlCheckPassed(): void
    {
        $this->shopIdProvider->expects($this->atLeastOnce())->method('getShopId');

        $this->appUrlVerifier->method('verifyForAdministration')->willReturn(true);
        $this->appUrlVerifier->method('getCurrentState')->willReturn(
            new VerificationState('https://app.url', VerificationStatus::PASS, 1, new \DateTimeImmutable(), info: null, statusCode: 204),
        );

        $content = $this->createController()->config(Context::createDefaultContext(), Request::create('http://localhost'))->getContent();
        static::assertIsString($content);

        $data = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);

        static::assertTrue($data['settings']['appUrlReachable']);
        static::assertNull($data['settings']['appUrlStatusCode']);
    }

    public function testConfigReturnsHideUpdateModuleWhenEnabled(): void
    {
        $this->shopIdProvider->expects($this->atLeastOnce())->method('getShopId');

        $response = $this->createController(hideUpdateModule: true)->config(Context::createDefaultContext(), Request::create('http://localhost'));
        $content = $response->getContent();
        static::assertIsString($content);

        $data = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);

        static::assertArrayHasKey('settings', $data);
        static::assertArrayHasKey('hideUpdateModule', $data['settings']);
        static::assertTrue($data['settings']['hideUpdateModule']);
    }

    /**
     * @return iterable<string, array{string|null, string|null}>
     */
    public static function returnsFirstMigrationDateProvider(): iterable
    {
        yield 'null when migration info returns null' => [null, null];
        yield 'date string from migration info' => ['2020-01-01T00:00:00.123+00:00', '2020-01-01T00:00:00.123+00:00'];
    }

    public static function aclProtectedRouteProvider(): \Generator
    {
        yield 'queue stats' => ['api.info.queue'];
        yield 'message stats' => ['api.info.message-stats'];
    }

    public function testConfigDispatchesMediaFileExtensionWhitelistEventOnlyOnce(): void
    {
        $this->shopIdProvider->expects($this->atLeastOnce())->method('getShopId');

        $dispatchCount = 0;
        $this->eventDispatcher->addListener(
            MediaFileExtensionWhitelistEvent::class,
            function () use (&$dispatchCount): void {
                ++$dispatchCount;
            }
        );

        $this->createController()->config(Context::createDefaultContext(), Request::create('http://localhost'));

        static::assertSame(
            1,
            $dispatchCount,
            'MediaFileExtensionWhitelistEvent must be dispatched exactly once per /api/_info/config request'
        );
    }

    /**
     * A real instance over a registry whose only default binding, for $type, is scoped over product and category.
     */
    private function defaultBindingRootSourcesRestricting(string $type): DefaultBindingRootSources
    {
        $scoped = [RootSourceConfigMap::MARKER => ['product' => 'productId', 'category' => 'categoryId']];
        $default = new BindingSpecification($type, $type, $type, ['breadcrumb' => new LoaderBinding('entity', ['property' => $scoped])], [], 'core');

        $bindingRegistry = static::createStub(AbstractContentSystemBindingSpecificationRegistry::class);
        $bindingRegistry->method('all')->willReturn([$default->qualifiedId() => $default]);

        return new DefaultBindingRootSources($bindingRegistry, new RootSourceRegistry(
            entityTypes: ['category', 'product'],
            sectionSources: new ServiceLocator([]),
            noneSource: new NoneSpecificationSource(),
            entitySources: [],
        ));
    }

    /**
     * Validates $content against the 200 response schema of the Admin API path file `<$route>.json`, served at `/_info/<$route>.json`.
     */
    private function assertMatchesResponseSchema(string $route, string $content): void
    {
        $schema = json_decode((string) file_get_contents(\dirname(__DIR__, 6) . '/src/Core/Framework/Api/ApiDefinition/Generator/Schema/AdminApi/paths/' . $route . '.json'), true, 512, \JSON_THROW_ON_ERROR);
        $responseSchema = Helper::toJSON($schema['paths']['/_info/' . $route . '.json']['get']['responses']['200']['content']['application/json']['schema']);
        static::assertInstanceOf(\stdClass::class, $responseSchema);
        static::assertTrue((new Validator())->validate(json_decode($content, false, 512, \JSON_THROW_ON_ERROR), $responseSchema)->isValid());
    }

    private function bindingSpecification(string $type = 'media-gallery'): BindingSpecification
    {
        return new BindingSpecification('media-picker', $type, 'Media Picker', [], [], 'core');
    }

    /**
     * @param list<SlotSpecification> $slots
     */
    private function repeatingType(string $name, array $slots): ContentSystemElementTypeSpecification
    {
        return new ContentSystemElementTypeSpecification($name, $name, '', null, null, new CopilotSpecification('', []), [], $slots);
    }

    private function alertTypeSpecification(int $priority = 0, ?string $illustration = null, ?string $labelSnippet = null): ContentSystemElementTypeSpecification
    {
        return new ContentSystemElementTypeSpecification(
            name: 'Sw:Alert',
            label: 'Alert',
            description: 'Alert component',
            icon: null,
            category: null,
            copilot: new CopilotSpecification('Alert summary', []),
            properties: [],
            slots: [],
            source: 'core',
            priority: $priority,
            illustration: $illustration,
            labelSnippet: $labelSnippet,
        );
    }

    private function styleOption(): StyleOptionSpecification
    {
        return new StyleOptionSpecification(
            'col-span',
            new StyleOptionValueType(StyleOptionValueType::TYPE_INTEGER, null, ['min' => 1, 'max' => 12], null, null),
            true,
            null,
            'core',
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function getConfigData(): array
    {
        $content = $this->createController()
            ->config(Context::createDefaultContext(), Request::create('http://localhost'))
            ->getContent();

        static::assertIsString($content);

        return json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string> $adminWorkerTransports
     */
    private function createController(
        array $adminWorkerTransports = ['slow'],
        bool $hideUpdateModule = false,
        ?ContentSystemDataLoaderSchemaGenerator $dataLoaderSchemaGenerator = null,
        ?AbstractContentSystemElementTypeRegistry $elementTypeRegistry = null,
        ?AbstractContentSystemStyleOptionRegistry $styleOptionRegistry = null,
        ?RootSourceRegistry $rootSourceRegistry = null,
        ?AbstractContentSystemBindingSpecificationRegistry $bindingSpecificationRegistry = null,
        ?StoredSchemaResolver $storedSchemaResolver = null,
        ?AbstractContentSystemLayoutPresetRegistry $layoutPresetRegistry = null,
        ?AbstractContentSystemMappingCandidateRegistry $mappingCandidateRegistry = null,
        ?DefaultBindingRootSources $defaultBindingRootSources = null,
        ?DraftLayoutDecoder $draftLayoutDecoder = null,
    ): InfoController {
        $parameterBag = new ParameterBag([
            'shopware.html_sanitizer.enabled' => true,
            'shopware.filesystem.allowed_extensions' => [],
            'shopware.filesystem.private_allowed_extensions' => ['pdf', 'epub'],
            'shopware.admin_worker.transports' => $adminWorkerTransports,
            'shopware.admin_worker.enable_notification_worker' => true,
            'shopware.admin_worker.enable_queue_stats_worker' => true,
            'shopware.admin_worker.enable_admin_worker' => true,
            'kernel.shopware_version' => '6.6.9999999-dev',
            'kernel.shopware_version_revision' => 'PHPUnit',
            'shopware.media.enable_url_upload_feature' => true,
            'shopware.staging.administration.show_banner' => false,
            'shopware.deployment.runtime_extension_management' => true,
            'shopware.auto_update.hide_module' => $hideUpdateModule,
        ]);

        return new InfoController(
            static::createStub(DefinitionService::class),
            $parameterBag,
            static::createStub(BusinessEventCollector::class),
            static::createStub(IncrementGatewayRegistry::class),
            $this->migrationInfo,
            $this->appUrlVerifier,
            static::createStub(ActiveAppsLoader::class),
            static::createStub(FlowActionCollector::class),
            new StaticSystemConfigService(),
            static::createStub(ApiRouteInfoResolver::class),
            StaticInAppPurchaseFactory::createWithFeatures(['SwagApp' => ['SwagApp_premium']]),
            $this->shopIdProvider,
            $this->statsService,
            $this->eventDispatcher,
            $dataLoaderSchemaGenerator ?? static::createStub(ContentSystemDataLoaderSchemaGenerator::class),
            $elementTypeRegistry ?? static::createStub(AbstractContentSystemElementTypeRegistry::class),
            $styleOptionRegistry ?? static::createStub(AbstractContentSystemStyleOptionRegistry::class),
            $rootSourceRegistry ?? static::createStub(RootSourceRegistry::class),
            $bindingSpecificationRegistry ?? static::createStub(AbstractContentSystemBindingSpecificationRegistry::class),
            $storedSchemaResolver ?? new StoredSchemaResolver(
                static::createStub(AbstractContentSystemBindingSpecificationRegistry::class),
                static::createStub(DataLoaderProvider::class),
            ),
            $layoutPresetRegistry ?? static::createStub(AbstractContentSystemLayoutPresetRegistry::class),
            $mappingCandidateRegistry ?? static::createStub(AbstractContentSystemMappingCandidateRegistry::class),
            new InlineMappingTokenParser(),
            null,
            new MediaFileExtensionListProvider($this->eventDispatcher, [], ['pdf', 'epub']),
            $this->versionHistory,
            $defaultBindingRootSources ?? new DefaultBindingRootSources(
                static::createStub(AbstractContentSystemBindingSpecificationRegistry::class),
                static::createStub(RootSourceRegistry::class),
            ),
            $draftLayoutDecoder ?? static::createStub(DraftLayoutDecoder::class),
        );
    }
}
