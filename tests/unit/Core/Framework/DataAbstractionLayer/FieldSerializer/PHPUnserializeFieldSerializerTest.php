<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DataAbstractionLayer\FieldSerializer;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\HydrationCache\HydrationCacheEntry;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\HydrationCache\HydrationCopyInterface;
use Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer\PHPUnserializeFieldSerializer;
use Shopware\Core\Framework\DataAbstractionLayer\Write\DataStack\KeyValuePair;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteParameterBag;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(PHPUnserializeFieldSerializer::class)]
class PHPUnserializeFieldSerializerTest extends TestCase
{
    private PHPUnserializeFieldSerializer $serializer;

    private JsonField $field;

    protected function setUp(): void
    {
        $this->serializer = new PHPUnserializeFieldSerializer();
        $this->field = new JsonField('payload', 'payload');
        HydrationCopyStub::$unserializations = 0;
        HydrationCopyStub::$lastSource = null;
    }

    public function testEncodeRequiresAnIndexer(): void
    {
        $this->expectExceptionObject(DataAbstractionLayerException::serializedFieldRequiresIndexer());
        iterator_to_array($this->serializer->encode($this->field, EntityExistence::createEmpty(), new KeyValuePair('payload', 'value', true), static::createStub(WriteParameterBag::class)));
    }

    public function testNullIsDecodedToNull(): void
    {
        static::assertNull($this->serializer->decode($this->field, null));
    }

    public function testSmallPayloadsShareTemplatesAndIsolateMutations(): void
    {
        $payload = serialize(new HydrationCopyStub(['amount' => 10]));
        $first = $this->serializer->decode($this->field, $payload);
        $second = $this->serializer->decode($this->field, $payload);
        static::assertInstanceOf(HydrationCopyStub::class, $first);
        static::assertInstanceOf(HydrationCopyStub::class, $second);
        static::assertNotSame($first, $second);
        static::assertSame(1, HydrationCopyStub::$unserializations);
        $source = HydrationCopyStub::$lastSource;
        static::assertNotNull($source);

        $first->replaceData(['amount' => 20]);
        static::assertSame(['amount' => 10], $second->data);
        static::assertNotNull($source->get());
        $third = $this->serializer->decode($this->field, $payload);
        static::assertInstanceOf(HydrationCopyStub::class, $third);
        static::assertSame(['amount' => 10], $third->data);
        static::assertSame(1, HydrationCopyStub::$unserializations);

        $second->replaceData([]);
        $third->replaceData([]);
        static::assertNull($source->get());
        $fresh = $this->serializer->decode($this->field, $payload);
        static::assertInstanceOf(HydrationCopyStub::class, $fresh);
        static::assertSame(['amount' => 10], $fresh->data);
        static::assertSame(2, HydrationCopyStub::$unserializations);
    }

    public function testMoreThanEightLiveFamiliesKeepTheirTemplates(): void
    {
        $copies = [];
        for ($i = 0; $i < 16; ++$i) {
            $copies[] = $this->serializer->decode($this->field, serialize(new HydrationCopyStub(['family' => $i])));
        }
        $again = $this->serializer->decode($this->field, serialize(new HydrationCopyStub(['family' => 0])));
        static::assertEquals($copies[0], $again);
        static::assertNotSame($copies[0], $again);
        static::assertSame(16, HydrationCopyStub::$unserializations);
    }

    public function testReleasingCopiesAlsoReleasesTheTemplate(): void
    {
        $payload = serialize(new HydrationCopyStub(['amount' => 10]));
        $copy = $this->serializer->decode($this->field, $payload);
        $source = HydrationCopyStub::$lastSource;
        static::assertNotNull($source);
        static::assertNotNull($source->get());
        unset($copy);
        static::assertNull($source->get());
        $fresh = $this->serializer->decode($this->field, $payload);
        static::assertInstanceOf(HydrationCopyStub::class, $fresh);
        static::assertSame(2, HydrationCopyStub::$unserializations);
    }

    public function testNonOptInObjectsInsideArraysAreNotShared(): void
    {
        $payload = serialize([(object) ['amount' => 10]]);
        $first = $this->serializer->decode($this->field, $payload);
        $second = $this->serializer->decode($this->field, $payload);
        static::assertIsArray($first);
        static::assertIsArray($second);
        static::assertNotSame($first[0], $second[0]);
    }

    public function testCopiesDoNotKeepTheSerializerAlive(): void
    {
        $serializer = new PHPUnserializeFieldSerializer();
        $reference = \WeakReference::create($serializer);
        $copy = $serializer->decode($this->field, serialize(new HydrationCopyStub(['amount' => 10])));
        static::assertInstanceOf(HydrationCopyStub::class, $copy);
        $source = HydrationCopyStub::$lastSource;
        static::assertNotNull($source);
        unset($serializer);

        static::assertNull($reference->get());
        static::assertSame(['amount' => 10], $copy->data);
        $copy->replaceData([]);
        static::assertNull($source->get());
    }

    public function testAnObjectCanDeclineCopying(): void
    {
        $payload = serialize(new DecliningHydrationCopyStub());
        $first = $this->serializer->decode($this->field, $payload);
        $second = $this->serializer->decode($this->field, $payload);
        static::assertInstanceOf(DecliningHydrationCopyStub::class, $first);
        static::assertNotSame($first, $second);
    }
}

/**
 * @internal
 */
final class HydrationCopyStub implements HydrationCopyInterface
{
    public static int $unserializations = 0;

    /**
     * @var \WeakReference<self>|null
     */
    public static ?\WeakReference $lastSource = null;

    /**
     * @phpstan-ignore property.onlyWritten (Models ownership of the entry until mutation.)
     */
    private ?HydrationCacheEntry $hydrationCacheEntry = null;

    /**
     * @param array<string, int> $data
     */
    public function __construct(public array $data)
    {
    }

    public function __wakeup(): void
    {
        ++self::$unserializations;
        self::$lastSource = \WeakReference::create($this);
    }

    /**
     * @return array{data: array<string, int>}
     */
    public function __serialize(): array
    {
        return ['data' => $this->data];
    }

    public function __clone()
    {
        $this->hydrationCacheEntry = null;
    }

    public function copyForHydration(HydrationCacheEntry $entry): self
    {
        $copy = new self($this->data);
        $copy->hydrationCacheEntry = $entry;

        return $copy;
    }

    /**
     * @param array<string, int> $data
     */
    public function replaceData(array $data): void
    {
        $this->hydrationCacheEntry = null;
        $this->data = $data;
    }
}

/**
 * @internal
 */
final class DecliningHydrationCopyStub implements HydrationCopyInterface
{
    public function copyForHydration(HydrationCacheEntry $entry): ?self
    {
        return null;
    }
}
