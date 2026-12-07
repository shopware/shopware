<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Codec;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderConfigSerializerProvider;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredElementCodec;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredTreeCodec;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\ContentSystem\StubLoaderConfig;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(StoredTreeCodec::class)]
class StoredTreeCodecTest extends TestCase
{
    #[TestDox('decode then encode returns a multi-root forest unchanged')]
    public function testRoundTripOfAForest(): void
    {
        $wire = [
            ['id' => 'root-1', 'component' => 'core:text', 'properties' => ['title' => 'Hello']],
            ['id' => 'root-2', 'component' => 'core:text', 'properties' => []],
        ];

        $codec = $this->codec();

        static::assertSame($wire, $codec->encode($codec->decode($wire)));
    }

    #[TestDox('decode delegates each root to the element codec, so a nested child is decoded too')]
    public function testDecodeDelegatesNestedElementsToTheElementCodec(): void
    {
        $tree = $this->codec()->decode([
            [
                'id' => 'root-1',
                'component' => 'core:section',
                'properties' => [],
                'slots' => [
                    'main' => [
                        ['id' => 'child-1', 'component' => 'core:text', 'properties' => ['title' => 'Hello']],
                    ],
                ],
            ],
        ]);

        static::assertSame(['root-1', 'child-1'], $tree->ids());
        static::assertSame('Hello', $tree->find('child-1')?->property('title')?->asString());
    }

    #[TestDox('encodes a tree to the same bytes whatever order its map members were given in')]
    public function testEncodeToJsonOrdersMapMembersCanonically(): void
    {
        $codec = $this->codec();

        $given = $codec->decode([[
            'id' => 'root-1',
            'component' => 'core:section',
            'properties' => ['title' => 'Hello', 'config' => ['b' => 1, 'a' => 2]],
            'slots' => ['side' => [], 'main' => []],
        ]]);
        $reordered = $codec->decode([[
            'id' => 'root-1',
            'component' => 'core:section',
            'properties' => ['config' => ['a' => 2, 'b' => 1], 'title' => 'Hello'],
            'slots' => ['main' => [], 'side' => []],
        ]]);

        static::assertSame($codec->encodeToJson($given), $codec->encodeToJson($reordered));
    }

    #[TestDox('decodes the stored bytes back to the tree they were encoded from')]
    public function testDecodeJsonReadsWhatEncodeToJsonWrote(): void
    {
        $codec = $this->codec();
        $wire = [['id' => 'root-1', 'component' => 'core:text', 'properties' => ['title' => 'Hello']]];

        static::assertSame($wire, $codec->encode($codec->decodeJson($codec->encodeToJson($codec->decode($wire)))));
    }

    #[TestDox('decode then encode returns an empty forest unchanged')]
    public function testRoundTripOfAnEmptyForest(): void
    {
        $codec = $this->codec();

        static::assertSame([], $codec->encode($codec->decode([])));
    }

    #[TestDox('decode accepts an id repeated across roots, leaving that report to the tree')]
    public function testDecodeAcceptsADuplicateIdAcrossRoots(): void
    {
        // Uniqueness is a whole-forest invariant, so the codec — which sees one element at a time — must not
        // rule on it. StoredTree::duplicateElementIds() is the surface that reports it.
        $tree = $this->codec()->decode([
            ['id' => 'root-1', 'component' => 'core:text', 'properties' => []],
            ['id' => 'root-1', 'component' => 'core:text', 'properties' => []],
        ]);

        static::assertSame(['root-1'], $tree->duplicateElementIds());
    }

    #[TestDox('keeps a map with numeric keys a JSON object when ordering its members')]
    public function testEncodeToJsonKeepsANumericKeyedMapAnObject(): void
    {
        $codec = $this->codec();

        $json = $codec->encodeToJson($codec->decode([[
            'id' => 'root-1',
            'component' => 'core:text',
            'properties' => ['labels' => ['1' => 'one', '0' => 'zero']],
        ]]));

        static::assertStringContainsString('"labels":{"0":"zero","1":"one"}', $json);
    }

    #[TestDox('decode rejects a top-level value that is not a list')]
    public function testDecodeRejectsANonListTopLevelValue(): void
    {
        $this->expectExceptionObject(
            ContentSystemException::invalidFieldValueType('layout', 'list of elements', 'associative array')
        );

        $this->codec()->decode(['first' => ['id' => 'root-1', 'component' => 'core:text', 'properties' => []]]);
    }

    #[TestDox('decode rejects a root entry that is not an element array')]
    public function testDecodeRejectsAMalformedEntry(): void
    {
        $this->expectExceptionObject(
            ContentSystemException::invalidFieldValueType('layout[0]', 'array', 'string')
        );

        $this->codec()->decode(['root-1']);
    }

    #[TestDox('rejects stored bytes whose top level is a JSON object, even one with sequential numeric keys')]
    public function testDecodeJsonRejectsATopLevelObject(): void
    {
        $this->expectExceptionObject(
            ContentSystemException::invalidFieldValueType('layout', 'list of elements', 'object')
        );

        $this->codec()->decodeJson('{"0":{"id":"root-1","component":"core:text","properties":{}}}');
    }

    private function codec(): StoredTreeCodec
    {
        $configProvider = static::createStub(DataLoaderConfigSerializerProvider::class);
        $configProvider->method('decode')->willReturn(new StubLoaderConfig());

        return new StoredTreeCodec(new StoredElementCodec($configProvider));
    }
}
