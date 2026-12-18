<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Mapping\Inline;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Cache\RenderingCacheContext;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredValue;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\RepeatedSlotResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\ContentSystemElementTypeSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\CopilotSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotRepeatSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingExpander;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingExpansionBudget;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingMetadata;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingToken;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingTokenParser;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingCandidate;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingConsumers;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingRuntimeResolver;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceReference;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceResolution;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingSourceResolutionContext;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingTypeCompatibility;
use Shopware\Core\Framework\ContentSystem\Mapping\Registry\AbstractContentSystemMappingCandidateRegistry;
use Shopware\Core\Framework\ContentSystem\Mapping\StoredMappingInspector;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\ContentSystem\ContentSystemElementTypeSpecificationBuilder;
use Shopware\Core\Test\Stub\ContentSystem\MappingTestFactory;
use Shopware\Core\Test\Stub\ContentSystem\StubPathStruct;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeRegistry;
use Shopware\Core\Test\Stub\ContentSystem\TestMappingCandidateRegistry;

/**
 * The stored-tree rewrite that turns tokens into text before the mint reads a property.
 *
 * @internal
 */
#[Package('framework')]
#[CoversClass(InlineMappingExpander::class)]
class InlineMappingExpanderTest extends TestCase
{
    private const COMPONENT = 'Sw:Content:Text';

    private const LISTING = 'Sw:Test:Listing';

    public function testExpandsATokenInAnInlineMappableProperty(): void
    {
        $element = $this->element(['text' => StoredValue::ofString('Buy the {{map:product.name}} today')]);

        $expanded = $this->expandPrepared($this->expander(), [$element], $this->ambient(), 'product');

        static::assertSame('Buy the Shirt today', $expanded[0]->property('text')?->asString());
    }

    /**
     * The flag is the gate, not the token's own presence. Expanding on the strength of a token alone would make
     * `inlineMappable` advisory.
     */
    #[TestDox('preserves literal mapping syntax in a property that did not declare inlineMappable')]
    public function testLeavesATokenInAPropertyThatDidNotOptIn(): void
    {
        $element = $this->element(['other' => StoredValue::ofString('{{map:product.name}}')]);

        $expanded = $this->expandPrepared($this->expander(), [$element], $this->ambient(), 'product');

        static::assertSame('{{map:product.name}}', $expanded[0]->property('other')?->asString());
    }

    #[TestDox('removes an unavailable token while preserving surrounding authored text')]
    public function testRemovesAnUncataloguedTokenAndPreservesSurroundingText(): void
    {
        $element = $this->element(['text' => StoredValue::ofString('Buy {{map:product.secret}} today')]);

        $expanded = $this->expandPrepared($this->expander(), [$element], $this->ambient(), 'product');

        static::assertSame('Buy  today', $expanded[0]->property('text')?->asString());
    }

    public function testRemovesATokenWhenTheCataloguedSourceHasNoValue(): void
    {
        $element = $this->element(['text' => StoredValue::ofString('Buy {{map:product.name}} today')]);

        $expanded = $this->expandPrepared($this->expander(), [$element], ['product' => new StubPathStruct()], 'product');

        static::assertSame('Buy  today', $expanded[0]->property('text')?->asString());
    }

    public function testKeepsTheTextPropertyWhenTheResolvedValueIsAnEmptyString(): void
    {
        $element = $this->element(['text' => StoredValue::ofString('Name: {{map:product.name}}')]);

        $expanded = $this->expandPrepared($this->expander(), [$element], ['product' => new StubPathStruct(name: '')], 'product');

        static::assertSame('Name: ', $expanded[0]->property('text')?->asString());
    }

    #[TestDox('removes an uncatalogued token independently of render surface')]
    public function testRemovesAnUncataloguedToken(): void
    {
        $element = $this->element(['text' => StoredValue::ofString('{{map:product.secret}}')]);

        $expanded = $this->expandPrepared($this->expander(), [$element], $this->ambient(), 'product');

        static::assertSame('', $expanded[0]->property('text')?->asString());
    }

    #[TestDox('removes a malformed dotless mapping token before rendering')]
    public function testRemovesAMalformedDotlessToken(): void
    {
        $element = $this->element(['text' => StoredValue::ofString('Buy {{map:product}} today')]);

        $expanded = $this->expandPrepared($this->expander(), [$element], $this->ambient(), 'product');

        static::assertSame('Buy  today', $expanded[0]->property('text')?->asString());
    }

    #[TestDox('expands a plugin token for a rootless section source')]
    public function testExpandsPluginTokenForRootlessSectionSource(): void
    {
        $candidate = new MappingCandidate(
            path: 'plugin:example.message',
            label: 'currency code',
            description: '',
            group: 'plugin',
            valueType: 'string',
            source: new MappingSourceReference('plugin', 'example', path: 'message'),
        );
        $candidates = new TestMappingCandidateRegistry(
            candidates: [$candidate->path => $candidate],
            resolution: MappingSourceResolution::resolved('EUR'),
        );
        $expander = $this->expander($candidates);
        $element = $this->element(['text' => StoredValue::ofString('Currency: {{map:plugin:example.message}}')]);

        $expanded = $this->expandPrepared($expander, [$element], [], 'header');

        static::assertSame('Currency: EUR', $expanded[0]->property('text')?->asString());
    }

    #[TestDox('removes an unknown inline token for a rootless section source')]
    public function testRemovesUnknownTokenForRootlessSectionSource(): void
    {
        $element = $this->element(['text' => StoredValue::ofString('{{map:plugin:example.unknown}}')]);

        $expanded = $this->expandPrepared($this->expander(), [$element], [], 'header');

        static::assertSame('', $expanded[0]->property('text')?->asString());
    }

    #[TestDox('removes inline tokens when the layout has no root source')]
    public function testRemovesTokensWithoutARootSource(): void
    {
        $candidates = $this->createPartialMock(AbstractContentSystemMappingCandidateRegistry::class, ['getDecorated', 'forRootSource', 'cacheTagsForMapping', 'reset', 'resolveAdmittedSource']);
        $candidates->expects($this->never())->method('forRootSource');
        $candidates->expects($this->never())->method('resolveAdmittedSource');
        $element = $this->element(['text' => StoredValue::ofString('{{map:product.name}}')]);
        $forest = [$element];

        $expanded = $this->expandPrepared($this->expander($candidates), $forest, $this->ambient(), null);

        static::assertSame('', $expanded[0]->property('text')?->asString());
    }

    /**
     * Container strings are outside the inline mapping contract.
     */
    #[TestDox('preserves mapping-like text nested in a list or map property')]
    public function testPreservesTokensInsideContainerProperties(): void
    {
        $element = $this->element([
            'text' => StoredValue::ofMap([
                'nested' => StoredValue::ofList([StoredValue::ofString('{{map:product.name}}')]),
            ]),
        ]);

        $expanded = $this->expandPrepared($this->expander(), [$element], $this->ambient(), 'product');

        static::assertSame('{{map:product.name}}', $expanded[0]->property('text')?->asMap()['nested']->asList()[0]->asString());
    }

    #[TestDox('expands tokens in slot children too')]
    public function testExpandsNestedElements(): void
    {
        $child = $this->element(['text' => StoredValue::ofString('{{map:product.name}}')], id: 'child');
        $parent = new StoredElement(
            id: 'parent',
            component: self::COMPONENT,
            slots: ['content' => [$child]],
        );

        $expanded = $this->expandPrepared($this->expander(), [$parent], $this->ambient(), 'product');

        static::assertSame('Shirt', $expanded[0]->slots['content'][0]->property('text')?->asString());
    }

    #[TestDox('leaves a non-string property untouched')]
    public function testLeavesNonStringPropertiesUntouched(): void
    {
        $element = $this->element(['text' => StoredValue::ofInt(42)]);

        $expanded = $this->expandPrepared($this->expander(), [$element], $this->ambient(), 'product');

        static::assertSame(42, $expanded[0]->property('text')?->asInt());
    }

    /**
     * An unregistered component is reported as an intrinsic violation elsewhere; its authored text remains.
     */
    #[TestDox('preserves mapping-like text on an unregistered component')]
    public function testLeavesATokenAloneOnAnUnregisteredComponent(): void
    {
        $element = $this->element(['text' => StoredValue::ofString('{{map:product.name}}')], component: 'Sw:Unknown');

        $expanded = $this->expandPrepared($this->expander(), [$element], $this->ambient(), 'product');

        static::assertSame('{{map:product.name}}', $expanded[0]->property('text')?->asString());
    }

    public function testOversizedExpandedPropertyAbortsRendering(): void
    {
        $element = $this->element([
            'text' => StoredValue::ofString('<p>' . str_repeat('{{map:product.name}}', 17) . '</p>'),
            'other' => StoredValue::ofString('Unaffected'),
        ]);

        $this->expectExceptionObject(ContentSystemException::inlineMappingExpansionTooLarge(1048576, 'property'));

        $this->expandPrepared(
            $this->expander(),
            [$element],
            ['product' => new StubPathStruct(name: str_repeat('x', 65536))],
            'product',
        );
    }

    public function testAllowsExactlyOneMiBIncludingSurroundingMarkup(): void
    {
        $element = $this->element(['text' => StoredValue::ofString('<p>{{map:product.name}}</p>')]);
        $source = str_repeat('x', 1048576 - 7);

        $expanded = $this->expandPrepared($this->expander(), [$element], ['product' => new StubPathStruct(name: $source)], 'product');

        static::assertSame('<p>' . $source . '</p>', $expanded[0]->property('text')?->asString());
    }

    public function testCountsSanitizedOutputAgainstThePropertyLimit(): void
    {
        $element = $this->element(['text' => StoredValue::ofString('{{map:product.name}}')]);

        $this->expectExceptionObject(ContentSystemException::inlineMappingExpansionTooLarge(1048576, 'property'));

        $this->expandPrepared(
            $this->expander(),
            [$element],
            ['product' => new StubPathStruct(name: str_repeat('&', 209716))],
            'product',
        );
    }

    /**
     * Sanitizing removes the script, so only the source size bounds the sanitizer work of tokens repeating it.
     */
    public function testCountsTheSourceOfARepeatedValueThatSanitizingRemovesAgainstThePropertyLimit(): void
    {
        $element = $this->element(['text' => StoredValue::ofString(str_repeat('{{map:product.name}}', 3))]);

        $this->expectExceptionObject(ContentSystemException::inlineMappingExpansionTooLarge(1048576, 'property'));

        $this->expandPrepared(
            $this->expander(),
            [$element],
            ['product' => new StubPathStruct(name: '<script>' . str_repeat('x', 400000) . '</script>')],
            'product',
        );
    }

    public function testSharesTheRenderBudgetAcrossPropertiesRootsAndChildrenAndStopsResolving(): void
    {
        $candidate = new MappingCandidate('product.name', 'Name', '', 'basic', 'string');
        $candidates = $this->createPartialMock(AbstractContentSystemMappingCandidateRegistry::class, ['getDecorated', 'forRootSource', 'cacheTagsForMapping', 'reset', 'resolveAdmittedSource']);
        $candidates->method('forRootSource')->willReturn([$candidate->path => $candidate]);
        $candidates->expects($this->exactly(4))->method('resolveAdmittedSource')
            ->willReturn(MappingSourceResolution::resolved(str_repeat('x', 1048576)));
        $child = $this->element(['text' => StoredValue::ofString('{{map:product.name}}')], id: 'child');
        $parent = $this->element([
            'text' => StoredValue::ofString('{{map:product.name}}'),
            'caption' => StoredValue::ofString('{{map:product.name}}'),
        ], id: 'parent')->withSlots(['content' => [$child]]);
        $forest = [$parent];
        foreach (['second-root', 'over-budget'] as $id) {
            $forest[] = $this->element(['text' => StoredValue::ofString('{{map:product.name}}')], id: $id);
        }

        $this->expectExceptionObject(ContentSystemException::inlineMappingExpansionTooLarge(4194304, 'render'));

        $this->expandPrepared($this->expander($candidates), $forest, [], 'product');
    }

    public function testPropertyFailureStopsBeforeResolvingLaterProperties(): void
    {
        $candidate = new MappingCandidate('product.name', 'Name', '', 'basic', 'string');
        $candidates = $this->createPartialMock(AbstractContentSystemMappingCandidateRegistry::class, ['getDecorated', 'forRootSource', 'cacheTagsForMapping', 'reset', 'resolveAdmittedSource']);
        $candidates->method('forRootSource')->willReturn([$candidate->path => $candidate]);
        $candidates->expects($this->once())->method('resolveAdmittedSource')
            ->willReturn(MappingSourceResolution::resolved(str_repeat('x', 1048576)));
        $forest = [];
        foreach (['first', 'second', 'third', 'fourth', 'fifth'] as $id) {
            $forest[] = $this->element(['text' => StoredValue::ofString('{{map:product.name}}{{map:product.name}}')], id: $id);
        }

        $this->expectExceptionObject(ContentSystemException::inlineMappingExpansionTooLarge(1048576, 'property'));

        $this->expandPrepared($this->expander($candidates), $forest, [], 'product');
    }

    #[TestDox('consumes the budget its caller hands in, so a render shares one budget across every expansion')]
    public function testConsumesTheBudgetItIsHandedIn(): void
    {
        $budget = new InlineMappingExpansionBudget();
        for ($property = 0; $property < 4; ++$property) {
            $budget->beginProperty();
            $budget->consume(InlineMappingExpansionBudget::MAX_PROPERTY_BYTES);
        }
        $element = $this->element(['text' => StoredValue::ofString('{{map:product.name}}')]);

        $this->expectExceptionObject(ContentSystemException::inlineMappingExpansionTooLarge(InlineMappingExpansionBudget::MAX_RENDER_BYTES, 'render'));

        $this->expandPrepared($this->expander(), [$element], $this->ambient(), 'product', $budget);
    }

    #[TestDox('leaves a text with an admitted item token authored, for the per-item expansion')]
    public function testLeavesATextWithAnAdmittedItemTokenForThePerItemExpansion(): void
    {
        $card = $this->element([
            'text' => StoredValue::ofString('{{map:category.name}}: {{map:item@product.name}}'),
            'caption' => StoredValue::ofString('{{map:category.name}}'),
        ], id: 'card');

        $expanded = $this->expandPrepared($this->expander(), [$this->listing([$card])], $this->categoryAmbient(), 'category');

        $text = $expanded[0]->slots['card'][0];
        static::assertSame('{{map:category.name}}: {{map:item@product.name}}', $text->property('text')?->asString());
        static::assertSame('Shoes', $text->property('caption')?->asString());
    }

    #[TestDox('removes an item token outside every repeated slot like an unavailable root token')]
    public function testRemovesAnItemTokenOutsideARepeatedSlot(): void
    {
        $element = $this->element(['text' => StoredValue::ofString('{{map:category.name}} [{{map:item@product.name}}]')]);

        $expanded = $this->expandPrepared($this->expander(), [$element], $this->categoryAmbient(), 'category');

        static::assertSame('Shoes []', $expanded[0]->property('text')?->asString());
    }

    #[TestDox('removes an item token the item catalogue does not offer and expands the rest of the text once')]
    public function testRemovesAnItemTokenTheItemCatalogueDoesNotOffer(): void
    {
        $card = $this->element(['text' => StoredValue::ofString('{{map:category.name}} [{{map:item@product.secret}}]')], id: 'card');

        $expanded = $this->expandPrepared($this->expander(), [$this->listing([$card])], $this->categoryAmbient(), 'category');

        static::assertSame('Shoes []', $expanded[0]->slots['card'][0]->property('text')?->asString());
    }

    public function testCollectsOnlyTheRootPathsOfAnElementsTokens(): void
    {
        $element = $this->element(['text' => StoredValue::ofString('{{map:category.name}} {{map:item@product.name}}')]);
        $tokens = [];
        $this->collectTokens([$element], $tokens);

        static::assertSame(['category.name'], $this->expander()->mappingPaths($element, new InlineMappingMetadata($tokens)));
    }

    /**
     * @param array<string, list<int>> $expected property key => offsets of its admitted item tokens
     */
    #[DataProvider('admittedItemTokenCases')]
    public function testAdmitsTheItemTokensOfEachProperty(string $text, ?string $itemSource, array $expected): void
    {
        $element = $this->element([
            'text' => StoredValue::ofString($text),
            'other' => StoredValue::ofString('{{map:item@product.name}}'),
            'caption' => StoredValue::ofInt(1),
        ]);
        $tokens = [];
        $this->collectTokens([$element], $tokens);

        $admitted = $this->expander()->admittedItemTokens($element, $itemSource, new InlineMappingMetadata($tokens), new RenderingCacheContext());

        static::assertSame($expected, array_map(array_keys(...), $admitted));
        foreach ($admitted as $candidates) {
            foreach ($candidates as $candidate) {
                static::assertSame('product.name', $candidate->path);
            }
        }
    }

    /**
     * @return iterable<string, array{string, string|null, array<string, list<int>>}>
     */
    public static function admittedItemTokenCases(): iterable
    {
        yield 'an admitted item token among other tokens makes the text per item' => ['{{map:item@product.secret}} {{map:item@product.name}}', 'product', ['text' => [28]]];
        yield 'outside a repeated slot nothing is per item' => ['{{map:item@product.name}}', null, []];
        yield 'an item token the item catalogue does not offer is not per item' => ['{{map:item@product.secret}}', 'product', []];
        yield 'a root token is not per item' => ['{{map:product.name}}', 'product', []];
        yield 'a malformed item token is not per item' => ['{{map:item@product}}', 'product', []];
        yield 'an item token inside markup is not per item' => ['<a title="{{map:item@product.name}}">x</a>', 'product', []];
    }

    #[TestDox('expands a text once per item, item tokens against the item and root tokens against the root source, sanitized')]
    public function testExpandsATextForEachItem(): void
    {
        $element = $this->element(['text' => StoredValue::ofString('<p>{{map:category.name}}: {{map:item@product.name}}{{map:item@product.secret}}</p>')]);

        $expanded = $this->expandForItems(
            $element,
            [new StubPathStruct(name: '<b>Shirt</b>'), new StubPathStruct(name: 'Socks')],
            $this->categoryAmbient(),
            'category',
        );

        static::assertSame([
            ['text' => '<p>Shoes: <b>Shirt</b></p>'],
            ['text' => '<p>Shoes: Socks</p>'],
        ], $expanded);
    }

    /**
     * On a product page the root source and the item source are both `product`, so only the token's own syntax
     * tells the page's product from the current item.
     */
    #[TestDox('expands a root token against the page product and an item token of the same path against each item')]
    public function testRootAndItemTokensOfTheSamePathResolveAgainstTheirOwnScope(): void
    {
        $element = $this->element(['text' => StoredValue::ofString('{{map:product.name}} / {{map:item@product.name}}')]);

        $expanded = $this->expandForItems(
            $element,
            [new StubPathStruct(name: 'A'), new StubPathStruct(name: 'B')],
            ['product' => new StubPathStruct(name: 'Page')],
            'product',
        );

        static::assertSame([['text' => 'Page / A'], ['text' => 'Page / B']], $expanded);
    }

    #[TestDox('removes only the token of an item whose value is missing, null or has no text form, and substitutes an empty string')]
    public function testAnItemValueWithoutTextRemovesOnlyItsToken(): void
    {
        $candidates = new TestMappingCandidateRegistry(
            candidates: [
                'product.name' => new MappingCandidate('product.name', 'a label', 'a description', 'basic', 'string'),
                'product.child' => new MappingCandidate('product.child', 'a label', 'a description', 'basic', 'string'),
            ],
            resolution: static function (string $rootSource, MappingSourceReference $source, MappingSourceResolutionContext $context): MappingSourceResolution {
                $item = $context->rootValues[$source->id] ?? null;
                $values = $item instanceof StubPathStruct ? $item->getVars() : [];

                return \array_key_exists($source->path ?? '', $values) && $values[$source->path ?? ''] !== 'missing'
                    ? MappingSourceResolution::resolved($values[$source->path ?? ''])
                    : MappingSourceResolution::noValue();
            },
        );
        $element = $this->element(['text' => StoredValue::ofString('[{{map:item@product.name}}|{{map:item@product.child}}]')]);

        $expanded = $this->expandForItems(
            $element,
            [
                new StubPathStruct(name: 'missing'),
                new StubPathStruct(name: null),
                new StubPathStruct(name: ''),
                new StubPathStruct(name: 'Shirt', child: new StubPathStruct(name: 'a struct')),
            ],
            [],
            null,
            $this->expander($candidates),
        );

        static::assertSame([['text' => '[|]'], ['text' => '[|]'], ['text' => '[|]'], ['text' => '[Shirt|]']], $expanded);
    }

    #[TestDox('resolves a root token once for all items and does not admit an item token again per item')]
    public function testResolvesARootTokenOnceAndAdmitsNoItemTokenAgain(): void
    {
        $catalogueReads = [];
        $rootResolutions = 0;
        $candidates = new TestMappingCandidateRegistry(
            candidates: static function (string $rootSource) use (&$catalogueReads): array {
                $catalogueReads[] = $rootSource;

                return [$rootSource . '.name' => new MappingCandidate($rootSource . '.name', 'a label', 'a description', 'basic', 'string')];
            },
            resolution: static function (string $rootSource, MappingSourceReference $source, MappingSourceResolutionContext $context) use (&$rootResolutions): MappingSourceResolution {
                if ($rootSource === 'category') {
                    ++$rootResolutions;
                }

                $value = $context->rootValues[$source->id] ?? null;

                return MappingSourceResolution::resolved($value instanceof StubPathStruct ? $value->name : null);
            },
        );
        $expander = $this->expander($candidates);
        $element = $this->element(['text' => StoredValue::ofString('{{map:category.name}}/{{map:item@product.name}}')]);
        $tokens = [];
        $this->collectTokens([$element], $tokens);
        $metadata = new InlineMappingMetadata($tokens);
        $admitted = $expander->admittedItemTokens($element, 'product', $metadata, new RenderingCacheContext());
        $catalogueReads = [];

        $expanded = $expander->expandForItems(
            $element,
            $admitted,
            'product',
            [new StubPathStruct(name: 'Shirt'), new StubPathStruct(name: 'Socks'), new StubPathStruct(name: 'Hat')],
            $this->categoryAmbient(),
            'category',
            new RenderingCacheContext(),
            [],
            $metadata,
            new InlineMappingExpansionBudget(),
        );

        static::assertSame([['text' => 'Shoes/Shirt'], ['text' => 'Shoes/Socks'], ['text' => 'Shoes/Hat']], $expanded);
        static::assertSame(1, $rootResolutions);
        // WHY: The root token reads the catalogue once to be admitted and once to be resolved; each item resolution
        // reads it only in the registry's own source check.
        static::assertSame(['category' => 2, 'product' => 3], array_count_values($catalogueReads));
    }

    #[TestDox('answers one empty expansion per item when no property is expanded per item')]
    public function testExpandsNothingWithoutAnAdmittedItemToken(): void
    {
        $element = $this->element(['text' => StoredValue::ofString('{{map:item@product.name}}')]);

        static::assertSame(
            [[], []],
            $this->expander()->expandForItems($element, [], 'product', [new StubPathStruct(), new StubPathStruct()], [], null, new RenderingCacheContext(), [], new InlineMappingMetadata(), new InlineMappingExpansionBudget()),
        );
    }

    public function testAnItemExpansionRemovesARootTokenWithoutARootSource(): void
    {
        $element = $this->element(['text' => StoredValue::ofString('{{map:category.name}}{{map:item@product.name}}')]);

        static::assertSame([['text' => 'Shirt']], $this->expandForItems($element, [new StubPathStruct(name: 'Shirt')], [], null));
    }

    #[TestDox('counts every per-item expansion against the budget it is handed, a root token\'s write included')]
    public function testAnItemExpansionConsumesTheRenderBudget(): void
    {
        $element = $this->element(['text' => StoredValue::ofString('{{map:category.name}}{{map:item@product.name}}')]);
        $items = array_fill(0, 5, new StubPathStruct(name: 'x'));
        $ambient = ['category' => new StubPathStruct(name: str_repeat('y', InlineMappingExpansionBudget::MAX_PROPERTY_BYTES - 1))];

        $this->expectExceptionObject(ContentSystemException::inlineMappingExpansionTooLarge(InlineMappingExpansionBudget::MAX_RENDER_BYTES, 'render'));

        $this->expandForItems($element, $items, $ambient, 'category');
    }

    /**
     * Admits the element's item tokens against `product`, then expands them for the given items.
     *
     * @param list<mixed> $items
     * @param array<string, mixed> $ambient
     *
     * @return list<array<string, string>>
     */
    private function expandForItems(StoredElement $element, array $items, array $ambient, ?string $rootSource, ?InlineMappingExpander $expander = null): array
    {
        $expander ??= $this->expander();
        $tokens = [];
        $this->collectTokens([$element], $tokens);
        $metadata = new InlineMappingMetadata($tokens);
        $cacheContext = new RenderingCacheContext();

        return $expander->expandForItems(
            $element,
            $expander->admittedItemTokens($element, 'product', $metadata, $cacheContext),
            'product',
            $items,
            $ambient,
            $rootSource,
            $cacheContext,
            [],
            $metadata,
            new InlineMappingExpansionBudget(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function ambient(): array
    {
        return ['product' => new StubPathStruct(name: 'Shirt')];
    }

    /**
     * @return array<string, mixed>
     */
    private function categoryAmbient(): array
    {
        return ['category' => new StubPathStruct(name: 'Shoes')];
    }

    /**
     * @param list<StoredElement> $cards
     */
    private function listing(array $cards): StoredElement
    {
        return new StoredElement(id: 'listing', component: self::LISTING, slots: ['card' => $cards]);
    }

    /**
     * @param array<string, StoredValue> $properties
     */
    private function element(array $properties, string $id = 'el-1', string $component = self::COMPONENT): StoredElement
    {
        return new StoredElement(id: $id, component: $component, properties: $properties);
    }

    /**
     * @param list<StoredElement> $forest
     * @param array<string, mixed> $ambient
     *
     * @return list<StoredElement>
     */
    private function expandPrepared(
        InlineMappingExpander $expander,
        array $forest,
        array $ambient,
        ?string $rootSource,
        InlineMappingExpansionBudget $budget = new InlineMappingExpansionBudget(),
    ): array {
        $tokens = [];
        $this->collectTokens($forest, $tokens);

        return $expander->expand($forest, $ambient, $rootSource, inlineMappings: new InlineMappingMetadata($tokens), cacheContext: new RenderingCacheContext(), loaderValues: [], budget: $budget);
    }

    /**
     * @param list<StoredElement> $forest
     * @param array<string, array<string, list<InlineMappingToken>>> $tokens
     */
    private function collectTokens(array $forest, array &$tokens): void
    {
        $parser = new InlineMappingTokenParser();

        foreach ($forest as $element) {
            foreach ($element->properties() as $key => $value) {
                if ($value->isString()) {
                    $parsed = $parser->parse($value->asString());
                    if ($parsed !== []) {
                        $tokens[$element->id][(string) $key] = $parsed;
                    }
                }
            }

            foreach ($element->slots as $children) {
                $this->collectTokens($children, $tokens);
            }
        }
    }

    private function expander(?AbstractContentSystemMappingCandidateRegistry $candidates = null): InlineMappingExpander
    {
        if ($candidates === null) {
            $candidates = new TestMappingCandidateRegistry(
                candidates: static fn (string $rootSource): array => match ($rootSource) {
                    'product' => ['product.name' => new MappingCandidate('product.name', 'a label', 'a description', 'basic', 'string')],
                    'category' => ['category.name' => new MappingCandidate('category.name', 'a label', 'a description', 'basic', 'string')],
                    default => [],
                },
                resolution: static function (string $rootSource, MappingSourceReference $source, MappingSourceResolutionContext $context): MappingSourceResolution {
                    $root = $context->rootValues[$source->id] ?? null;

                    $values = $root instanceof StubPathStruct ? $root->getVars() : [];

                    return \array_key_exists($source->path ?? '', $values)
                        ? MappingSourceResolution::resolved($values[$source->path ?? ''])
                        : MappingSourceResolution::noValue();
                },
            );
        }

        $mappingInspector = $this->mappingInspector($candidates);
        $runtime = new MappingRuntimeResolver($candidates, $mappingInspector);

        return new InlineMappingExpander(
            $mappingInspector,
            new InlineMappingTokenParser(),
            MappingTestFactory::interpolator($candidates, $mappingInspector),
            $runtime,
            new RepeatedSlotResolver($this->typeRegistry()),
        );
    }

    /**
     * `text` opts in, `other` does not, which is what makes the flag check observable rather than incidental. The
     * listing's `card` slot repeats over its `products` with the item source `product`.
     */
    private function typeRegistry(): AbstractContentSystemElementTypeRegistry
    {
        return TestElementTypeRegistry::of([
            self::COMPONENT => ContentSystemElementTypeSpecificationBuilder::create(self::COMPONENT)
                ->primitive('text', 'string', inlineMappable: true)
                ->primitive('caption', 'string', inlineMappable: true)
                ->primitive('other', 'string')
                ->build(),
            self::LISTING => new ContentSystemElementTypeSpecification(
                self::LISTING,
                'Listing',
                '',
                null,
                null,
                new CopilotSpecification('', []),
                [],
                [new SlotSpecification('card', null, [], '', repeat: new SlotRepeatSpecification('products', 'product'))],
            ),
        ]);
    }

    private function mappingInspector(AbstractContentSystemMappingCandidateRegistry $candidates): StoredMappingInspector
    {
        return new StoredMappingInspector(
            $this->typeRegistry(),
            $candidates,
            new MappingTypeCompatibility(),
            new MappingConsumers(),
            new InlineMappingTokenParser(),
            new RepeatedSlotResolver($this->typeRegistry())
        );
    }
}
