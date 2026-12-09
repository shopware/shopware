<?php
declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\FieldSerializer;

use Shopware\Core\Framework\DataAbstractionLayer\DataAbstractionLayerException;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Write\DataStack\KeyValuePair;
use Shopware\Core\Framework\DataAbstractionLayer\Write\EntityExistence;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteParameterBag;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;

/**
 * @internal
 *
 * Objects implementing HydrationCopyInterface can share weakly cached pristine templates.
 * Every decode returns an independent copy; other values are deserialized normally.
 * Entries remove themselves when their final hydration callback is discarded.
 */
#[Package('framework')]
class PHPUnserializeFieldSerializer extends AbstractFieldSerializer
{
    /**
     * @var array<string, \WeakReference<HydrationCacheEntry>>
     */
    private array $memoized = [];

    public function __construct()
    {
    }

    public function encode(Field $field, EntityExistence $existence, KeyValuePair $data, WriteParameterBag $parameters): \Generator
    {
        throw DataAbstractionLayerException::serializedFieldRequiresIndexer();
    }

    public function decode(Field $field, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if (!\is_string($value)) {
            return $this->unserialize($value);
        }

        $bytes = \strlen($value);
        $key = Hasher::hash($value);

        $entry = ($this->memoized[$key] ?? null)?->get();
        if ($entry !== null && $entry->bytes === $bytes) {
            return $entry->copy() ?? $this->unserialize($value);
        }

        $decoded = $this->unserialize($value);
        if (!$decoded instanceof HydrationCopyInterface) {
            return $decoded;
        }

        $entry = new HydrationCacheEntry($decoded, $bytes, $this->memoized, $key);

        return $entry->copy() ?? $decoded;
    }

    private function unserialize(mixed $value): mixed
    {
        /** @phpstan-ignore shopware.unserializeUsage */
        return \unserialize($value);
    }
}
