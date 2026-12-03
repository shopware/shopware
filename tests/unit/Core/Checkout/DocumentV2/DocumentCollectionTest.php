<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\DocumentV2;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\DocumentV2\DocumentCollection;
use Shopware\Core\Checkout\DocumentV2\DocumentEntity;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(DocumentCollection::class)]
class DocumentCollectionTest extends TestCase
{
    public function testSortsNewestFirstAndPreservesPrecisionTiesKeysAndEntities(): void
    {
        $firstTie = $this->createDocumentEntity('z-equal', new \DateTimeImmutable('2026-01-01 10:00:00.123456 +00:00'));
        $firstNull = $this->createDocumentEntity('z-null');
        $earlier = $this->createDocumentEntity('earlier', new \DateTimeImmutable('2026-01-01 10:00:00.123455 +00:00'));
        $secondTie = $this->createDocumentEntity('a-equal', new \DateTime('2026-01-01 11:00:00.123456 +01:00'));
        $latest = $this->createDocumentEntity('latest', new \DateTimeImmutable('2026-01-01 10:00:00.123457 +00:00'));
        $secondNull = $this->createDocumentEntity('a-null');
        $collection = new DocumentCollection([$firstTie, $firstNull, $earlier, $secondTie, $latest, $secondNull]);

        static::assertSame($collection, $collection->sortByCreationDateDescending());
        static::assertSame([
            'latest' => $latest,
            'z-equal' => $firstTie,
            'a-equal' => $secondTie,
            'earlier' => $earlier,
            'z-null' => $firstNull,
            'a-null' => $secondNull,
        ], $collection->getElements());
    }

    public function testSortsEmptyAndSingleCollections(): void
    {
        $empty = new DocumentCollection();
        static::assertSame($empty, $empty->sortByCreationDateDescending());
        static::assertSame([], $empty->getElements());
        $document = $this->createDocumentEntity('single', new \DateTimeImmutable('2026-01-01 10:00:00 +00:00'));
        $single = new DocumentCollection([$document]);

        static::assertSame($single, $single->sortByCreationDateDescending());
        static::assertSame(['single' => $document], $single->getElements());
        static::assertSame('document_collection', $single->getApiAlias());
    }

    private function createDocumentEntity(string $id, ?\DateTimeInterface $createdAt = null): DocumentEntity
    {
        $document = new DocumentEntity();
        $document->setId($id);
        if ($createdAt !== null) {
            $document->setCreatedAt($createdAt);
        }

        return $document;
    }
}
