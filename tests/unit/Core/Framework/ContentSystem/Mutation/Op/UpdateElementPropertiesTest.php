<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Mutation\Op;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredValue;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Mutation\Op\UpdateElementProperties;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\ContentSystem\ContentSystemElementTypeSpecificationBuilder;
use Shopware\Core\Test\Stub\ContentSystem\StoredElementBuilder;
use Shopware\Core\Test\Stub\ContentSystem\StubStruct;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeRegistry;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(UpdateElementProperties::class)]
class UpdateElementPropertiesTest extends TestCase
{
    private const TYPE = 'Sw:Test:Updatable';

    #[TestDox('replaces one property value and carries every other key verbatim, the undeclared storage key included')]
    public function testReplacesOneValueAndCarriesTheRest(): void
    {
        $tree = new StoredTree([$this->target()], null, []);

        $result = (new UpdateElementProperties($this->registry(), 'block-a', ['headline' => 'New'], []))->apply($tree);

        $properties = $this->propertiesOf($result, 'block-a');
        static::assertSame('New', $properties['headline']);
        static::assertSame('h1', $properties['tag']);
        static::assertSame('m-1', $properties['mediaId']);
        static::assertSame([Defaults::LANGUAGE_SYSTEM => 'Autumn sale'], $properties['label']);
    }

    #[TestDox('creates a declared property key on an element that does not carry it yet')]
    public function testCreatesAnAbsentKey(): void
    {
        $element = StoredElementBuilder::create(self::TYPE, 'block-a')->build();

        $result = (new UpdateElementProperties($this->registry(), 'block-a', ['columns' => 3], []))->apply(new StoredTree([$element], null, []));

        static::assertSame(3, $this->propertiesOf($result, 'block-a')['columns']);
    }

    /**
     * @param array<string, string|int|float|bool> $map
     */
    #[DataProvider('typedLanguageMapProvider')]
    #[TestDox('writes $_dataName exactly as supplied')]
    public function testWritesATypedLanguageMapAsSupplied(string $key, array $map): void
    {
        $result = (new UpdateElementProperties($this->registry(), 'block-a', [$key => $map], []))->apply(new StoredTree([$this->target()], null, []));

        static::assertSame($map, $this->propertiesOf($result, 'block-a')[$key]);
    }

    /**
     * @return iterable<string, array{string, array<string, string|int|float|bool>}>
     */
    public static function typedLanguageMapProvider(): iterable
    {
        yield 'a string language map on a translatable string' => [
            'label',
            [Defaults::LANGUAGE_SYSTEM => 'Autumn sale', Uuid::fromStringToHex('language-german') => 'Herbstschlussverkauf'],
        ];

        yield 'a boolean language map on a translatable boolean' => [
            'visible',
            [Defaults::LANGUAGE_SYSTEM => false, Uuid::fromStringToHex('language-german') => true],
        ];

        // `number` admits an integer entry beside a float one.
        yield 'a number language map holding an integer and a float on a translatable number' => [
            'ratio',
            [Defaults::LANGUAGE_SYSTEM => 2, Uuid::fromStringToHex('language-german') => 2.5],
        ];
    }

    #[TestDox('drops exactly the named property key and leaves every other key in place')]
    public function testRemovesAKey(): void
    {
        $result = (new UpdateElementProperties($this->registry(), 'block-a', [], ['headline']))->apply(new StoredTree([$this->target()], null, []));

        static::assertSame(['tag', 'label', 'mediaId'], array_keys($this->propertiesOf($result, 'block-a')));
    }

    #[TestDox('leaves a removed key with a declared type default absent instead of reseeding it')]
    public function testRemovedDefaultedKeyStaysAbsent(): void
    {
        $result = (new UpdateElementProperties($this->registry(), 'block-a', [], ['tag']))->apply(new StoredTree([$this->target()], null, []));

        static::assertArrayNotHasKey('tag', $this->propertiesOf($result, 'block-a'));
    }

    #[TestDox('clears a translatable property by dropping its key outright, never by leaving an empty language map behind')]
    public function testRemovesATranslatableKey(): void
    {
        // The removal gate reads only "declared and primitive", and a translatable property declares `string`,
        // so the op admits it without consulting requiredness; that distinction is drawn above the op.
        $result = (new UpdateElementProperties($this->registry(), 'block-a', [], ['label']))->apply(new StoredTree([$this->target()], null, []));

        static::assertSame(['headline', 'tag', 'mediaId'], array_keys($this->propertiesOf($result, 'block-a')));
    }

    #[TestDox('reports the target as the only affected element and mints nothing')]
    public function testReportsTheTargetAsAffectedNotCreated(): void
    {
        $update = new UpdateElementProperties($this->registry(), 'block-a', ['headline' => 'New'], []);
        $update->apply(new StoredTree([$this->target(), StoredElementBuilder::create(self::TYPE, 'block-b')->build()], null, []));

        static::assertSame(['block-a'], $update->affected());
        static::assertSame([], $update->created());
    }

    #[TestDox('splices the target in wholesale, so its untouched children stay the identical instances')]
    public function testUntouchedChildrenKeepInstanceIdentity(): void
    {
        $grandchild = StoredElementBuilder::create(self::TYPE, 'block-c')->build();
        $child = StoredElementBuilder::create(self::TYPE, 'block-b')->withSlot('content', [$grandchild])->build();
        $parent = StoredElementBuilder::create(self::TYPE, 'block-a')
            ->withProperty('headline', 'Old')
            ->withSlot('content', [$child])
            ->build();

        $result = (new UpdateElementProperties($this->registry(), 'block-a', ['headline' => 'New'], []))->apply(new StoredTree([$parent], null, []));

        $keptChild = $result->roots[0]->slots['content'][0];
        static::assertSame($child, $keptChild);
        static::assertSame($grandchild, $keptChild->slots['content'][0]);
    }

    #[TestDox('carries an untouched root sibling over with its value intact')]
    public function testUntouchedRootSiblingKeepsItsValue(): void
    {
        $sibling = StoredElementBuilder::create(self::TYPE, 'block-b')->withProperty('headline', 'Sibling')->build();

        $result = (new UpdateElementProperties($this->registry(), 'block-a', ['headline' => 'New'], []))
            ->apply(new StoredTree([$this->target(), $sibling], null, []));

        // Instance identity is deliberately unasserted: the module contract permits a result tree to alias an
        // input subtree by reference, so whether the sibling comes back as the same instance or an equal one is
        // not this op's promise to keep.
        static::assertEquals($sibling, $result->roots[1]);
    }

    #[TestDox('writes a present null under a non-translatable primitive')]
    public function testWritesAPresentNull(): void
    {
        $result = (new UpdateElementProperties($this->registry(), 'block-a', ['headline' => null], []))->apply(new StoredTree([$this->target()], null, []));

        $stored = $this->elementOf($result, 'block-a')->property('headline');
        static::assertNotNull($stored, 'the key is present, carrying the null variant');
        static::assertTrue($stored->isNull());
    }

    #[TestDox('detaches nothing, so the orphan and drop channels stay empty')]
    public function testDetachmentChannelsStayEmpty(): void
    {
        $update = new UpdateElementProperties($this->registry(), 'block-a', ['headline' => 'New'], ['tag']);
        $update->apply(new StoredTree([$this->target()], null, []));

        static::assertSame([], $update->orphaned());
        static::assertSame([], $update->droppedWiring());
        static::assertSame([], $update->droppedProperties());
    }

    #[TestDox('rejects an element id that is not in the tree with a 400')]
    public function testUnknownElementRejected(): void
    {
        $update = new UpdateElementProperties($this->registry(), 'ghost', ['headline' => 'New'], []);

        $this->expectExceptionObject(ContentSystemException::mutationTargetNotFound('ghost'));
        $update->apply(new StoredTree([$this->target()], null, []));
    }

    #[TestDox('rejects an element whose component is not a registered type with a 400')]
    public function testUnregisteredComponentRejected(): void
    {
        $element = StoredElementBuilder::create('Sw:Test:Ghost', 'block-a')->build();
        $update = new UpdateElementProperties($this->registry(), 'block-a', ['headline' => 'New'], []);

        $this->expectExceptionObject(ContentSystemException::mutationUnknownType('Sw:Test:Ghost'));
        $update->apply(new StoredTree([$element], null, []));
    }

    /**
     * @param array<array-key, mixed> $values
     * @param list<string> $removeKeys
     */
    #[DataProvider('undeclaredKeyProvider')]
    #[TestDox('rejects $_dataName with a 400')]
    public function testKeyThatIsNotADeclaredPrimitiveRejected(array $values, array $removeKeys, string $rejectedKey): void
    {
        $update = new UpdateElementProperties($this->registry(), 'block-a', $values, $removeKeys);

        $this->expectExceptionObject(ContentSystemException::mutationPropertyUnknown('block-a', $rejectedKey));
        $update->apply(new StoredTree([$this->target()], null, []));
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>, list<string>, string}>
     */
    public static function undeclaredKeyProvider(): iterable
    {
        yield 'a key the type does not declare at all' => [['ghost' => 'x'], [], 'ghost'];

        // A JSON member name such as "0" arrives as an integer array key and must still report as an unknown key.
        yield 'an integer-cast key in the value map' => [[0 => 'x'], [], '0'];

        // A union is declared but not primitive, so it fails the primitive half of the gate.
        yield 'a declared union property as a write target' => [['span' => 2], [], 'span'];

        yield 'a declared union property in the removal list' => [[], ['span'], 'span'];

        // A reference property is wiring, not a value: it is declared, so it passes the presence half of the
        // gate and is refused on the primitive half.
        yield 'a declared reference property as a write target' => [['media' => 'x'], [], 'media'];

        // A resolvedBy storage key is undeclared by design and first-class in storage, so it is carried when
        // unnamed and refused the moment the request names it.
        yield 'a resolvedBy storage key as a write target' => [['mediaId' => 'x'], [], 'mediaId'];

        yield 'an undeclared key in the removal list' => [[], ['ghost'], 'ghost'];

        yield 'a declared reference property in the removal list' => [[], ['media'], 'media'];

        yield 'a resolvedBy storage key in the removal list' => [[], ['mediaId'], 'mediaId'];
    }

    /**
     * @param array<array-key, mixed> $values
     */
    #[DataProvider('rejectedValueProvider')]
    #[TestDox('rejects $_dataName, naming the element, the key and the actual type')]
    public function testValueRejectedByTheDeclaredType(array $values, ContentSystemException $expected): void
    {
        $update = new UpdateElementProperties($this->registry(), 'block-a', $values, []);

        $this->expectExceptionObject($expected);
        $update->apply(new StoredTree([$this->target()], null, []));
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>, ContentSystemException}>
     */
    public static function rejectedValueProvider(): iterable
    {
        yield 'a value its declared type does not admit' => [
            ['columns' => 'three'],
            ContentSystemException::mutationPropertyValueRejected('block-a', 'columns', 'string'),
        ];

        // 'label' is declared `string` and translatable, so this same bare string would be admitted on the
        // non-translatable branch of PropertyType::admits(); only the translatable branch, which requires a
        // language map, refuses it.
        yield 'a bare string under a translatable key, which only a language map admits' => [
            ['label' => 'Autumn sale'],
            ContentSystemException::mutationPropertyValueRejected('block-a', 'label', 'string'),
        ];

        yield 'a bare boolean under a translatable boolean, which only a language map admits' => [
            ['visible' => false],
            ContentSystemException::mutationPropertyValueRejected('block-a', 'visible', 'bool'),
        ];

        // The entry is judged against the declared primitive, so a string entry fails the translatable boolean.
        yield 'a language map carrying a string entry under a translatable boolean' => [
            ['visible' => [Defaults::LANGUAGE_SYSTEM => 'false']],
            ContentSystemException::mutationPropertyValueRejected('block-a', 'visible', 'array'),
        ];

        // `number` admits an integer, never a boolean.
        yield 'a language map carrying a boolean entry under a translatable number' => [
            ['ratio' => [Defaults::LANGUAGE_SYSTEM => true]],
            ContentSystemException::mutationPropertyValueRejected('block-a', 'ratio', 'array'),
        ];

        // No translations is the key being absent and never an empty map. StoredValue::fromDecoded([]) yields
        // the list variant, since array_is_list([]) is true, and PropertyType::admits() refuses a list on the
        // translatable branch. The reported actual type is get_debug_type([]), 'array' for a list and a map alike.
        yield 'an empty language map under a translatable key' => [
            ['label' => []],
            ContentSystemException::mutationPropertyValueRejected('block-a', 'label', 'array'),
        ];

        // StoredValue::fromDecoded() refuses a non-finite float; a JSON 1e400 decodes to INF.
        yield 'an infinite float' => [
            ['columns' => \INF],
            ContentSystemException::mutationPropertyValueRejected('block-a', 'columns', 'float'),
        ];

        yield 'a NAN float' => [
            ['columns' => \NAN],
            ContentSystemException::mutationPropertyValueRejected('block-a', 'columns', 'float'),
        ];

        yield 'an infinite float inside a language map' => [
            ['ratio' => [Defaults::LANGUAGE_SYSTEM => \INF]],
            ContentSystemException::mutationPropertyValueRejected('block-a', 'ratio', 'array'),
        ];
    }

    #[TestDox('answers a non-finite float with a 400 carrying the value-rejected code, not the 500 of the stored-value read')]
    public function testNonFiniteFloatIsAClientError(): void
    {
        $update = new UpdateElementProperties($this->registry(), 'block-a', ['columns' => \INF], []);

        try {
            $update->apply(new StoredTree([$this->target()], null, []));
            static::fail('Expected the non-finite float to be rejected.');
        } catch (ContentSystemException $exception) {
            static::assertSame(400, $exception->getStatusCode());
            static::assertSame(ContentSystemException::MUTATION_PROPERTY_VALUE_REJECTED, $exception->getErrorCode());
        }
    }

    /**
     * @param array<string, string> $map
     */
    #[DataProvider('nonLanguageKeyProvider')]
    #[TestDox('rejects $_dataName with a 400')]
    public function testNonLanguageMapKeyRejected(array $map, string $rejectedKey): void
    {
        $update = new UpdateElementProperties($this->registry(), 'block-a', ['label' => $map], []);

        $this->expectExceptionObject(ContentSystemException::mutationPropertyLanguageKeyInvalid('block-a', 'label', $rejectedKey));
        $update->apply(new StoredTree([$this->target()], null, []));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function nonLanguageKeyProvider(): iterable
    {
        yield 'a locale code as a language-map key' => [
            [Defaults::LANGUAGE_SYSTEM => 'Autumn sale', 'de' => 'Herbstschlussverkauf'],
            'de',
        ];

        // Uuid::VALID_PATTERN is anchored lowercase-only hex, so an upper-case id fails the format rule with
        // no separate case check.
        yield 'an upper-case language id as a language-map key' => [
            [strtoupper(Defaults::LANGUAGE_SYSTEM) => 'Autumn sale'],
            strtoupper(Defaults::LANGUAGE_SYSTEM),
        ];
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string> $removeKeys
     */
    #[DataProvider('ruleOrderProvider')]
    #[TestDox('reports $_dataName')]
    public function testFirstFailingRuleReports(array $values, array $removeKeys, ContentSystemException $expected): void
    {
        $update = new UpdateElementProperties($this->registry(), 'block-a', $values, $removeKeys);

        $this->expectExceptionObject($expected);
        $update->apply(new StoredTree([$this->target()], null, []));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>, ContentSystemException}>
     */
    public static function ruleOrderProvider(): iterable
    {
        yield 'the unknown key ahead of the conflict it also is' => [
            ['ghost' => 'x'],
            ['ghost'],
            ContentSystemException::mutationPropertyUnknown('block-a', 'ghost'),
        ];

        yield 'the conflict ahead of the value rejection it also is' => [
            ['columns' => 'three'],
            ['columns'],
            ContentSystemException::mutationPropertyConflict('block-a', 'columns'),
        ];

        yield 'the conflict on a later removal key behind a removal key the request does not set' => [
            ['columns' => 3],
            ['headline', 'columns'],
            ContentSystemException::mutationPropertyConflict('block-a', 'columns'),
        ];

        // The failures sit on different keys in different lists, which a per-key evaluation cannot tell from the
        // spec's per-rule one when one key breaks both: an implementation that judged the value map before
        // scanning the removal list would report the rejection instead.
        yield 'the unknown removal key ahead of a value rejection on another key' => [
            ['columns' => 'three'],
            ['ghost'],
            ContentSystemException::mutationPropertyUnknown('block-a', 'ghost'),
        ];

        // An integer entry under the translatable string fails PropertyType::admits() before the key rule reads
        // the map, so the value rejection reports even though the same map also carries a non-language key.
        yield 'the value rejection ahead of the language-key rejection it also carries' => [
            ['label' => ['de' => 5]],
            [],
            ContentSystemException::mutationPropertyValueRejected('block-a', 'label', 'array'),
        ];

        // The two failures sit on different keys, and the language-key failure sits on the EARLIER key in
        // iteration order: only a per-rule evaluation (every value judged before any language key) reports
        // the value rejection here, so a per-key loop carrying both rules fails this case.
        yield 'the value rejection on a later key ahead of the language-key rejection on an earlier one' => [
            ['label' => ['de' => 'Herbstschlussverkauf'], 'columns' => 'three'],
            [],
            ContentSystemException::mutationPropertyValueRejected('block-a', 'columns', 'string'),
        ];
    }

    private function target(): StoredElement
    {
        return StoredElementBuilder::create(self::TYPE, 'block-a')
            ->withProperty('headline', 'Old')
            ->withProperty('tag', 'h1')
            ->withProperty('label', [Defaults::LANGUAGE_SYSTEM => 'Autumn sale'])
            // undeclared by design: a resolvedBy storage key the op carries while no request names it
            ->withProperty('mediaId', 'm-1')
            ->build();
    }

    private function registry(): AbstractContentSystemElementTypeRegistry
    {
        return TestElementTypeRegistry::of([
            self::TYPE => ContentSystemElementTypeSpecificationBuilder::create(self::TYPE)
                ->primitive('headline', 'string')
                ->primitive('tag', 'string', default: 'h1')
                ->primitive('label', 'string', translatable: true)
                ->primitive('visible', 'boolean', translatable: true)
                ->primitive('ratio', 'number', translatable: true)
                ->primitive('columns', 'integer')
                ->declared('span', ['integer', 'object'])
                ->reference('media', StubStruct::class)
                ->build(),
        ]);
    }

    private function elementOf(StoredTree $tree, string $id): StoredElement
    {
        $element = $tree->find($id);
        static::assertInstanceOf(StoredElement::class, $element);

        return $element;
    }

    /**
     * @return array<string, mixed>
     */
    private function propertiesOf(StoredTree $tree, string $id): array
    {
        return array_map(
            static fn (StoredValue $value): mixed => $value->jsonSerialize(),
            $this->elementOf($tree, $id)->properties()
        );
    }
}
