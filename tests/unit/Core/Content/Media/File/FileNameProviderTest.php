<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\File;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\File\FileNameProvider;
use Shopware\Core\Content\Media\File\WindowsStyleFileNameProvider;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Content\Media\MediaException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\PrefixFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(FileNameProvider::class)]
class FileNameProviderTest extends TestCase
{
    public function testFreeNameNeedsOneExactLookup(): void
    {
        $repository = new StaticEntityRepository([new MediaCollection()]);

        $fileName = (new WindowsStyleFileNameProvider($repository))
            ->provide('invoice', 'pdf', null, Context::createDefaultContext());

        static::assertSame('invoice', $fileName);
        static::assertEquals([new EqualsFilter('fileName', 'invoice')], $this->getFileNameFilters($repository));
    }

    public function testTakenNameLoadsRelatedMediaByPrefix(): void
    {
        $repository = new StaticEntityRepository([
            new MediaCollection([$this->createMedia('invoice')]),
            new MediaCollection([$this->createMedia('invoice'), $this->createMedia('invoice_(1)')]),
        ]);

        $fileName = (new WindowsStyleFileNameProvider($repository))
            ->provide('invoice', 'pdf', null, Context::createDefaultContext());

        static::assertSame('invoice_(2)', $fileName);
        static::assertEquals(
            [new EqualsFilter('fileName', 'invoice'), new PrefixFilter('fileName', 'invoice')],
            $this->getFileNameFilters($repository)
        );
    }

    /**
     * @deprecated tag:v6.8.0 - Remove together with the fallback in FileNameProvider
     */
    #[DisabledFeatures(['v6.8.0.0', 'v6.9.0.0'])]
    public function testNameWithoutOriginalPrefixIsStillUnique(): void
    {
        $repository = new StaticEntityRepository([
            new MediaCollection([$this->createMedia('invoice')]),
            new MediaCollection([$this->createMedia('invoice')]),
            new MediaCollection([$this->createMedia('invoice'), $this->createMedia('1-invoice')]),
        ]);

        $fileName = $this->createPrependingProvider($repository)
            ->provide('invoice', 'pdf', null, Context::createDefaultContext());

        static::assertSame('2-invoice', $fileName);
        static::assertEquals(
            [
                new EqualsFilter('fileName', 'invoice'),
                new PrefixFilter('fileName', 'invoice'),
                new ContainsFilter('fileName', 'invoice'),
            ],
            $this->getFileNameFilters($repository)
        );
    }

    public function testNameWithoutOriginalPrefixThrows(): void
    {
        $provider = $this->createPrependingProvider(new StaticEntityRepository([
            new MediaCollection([$this->createMedia('invoice')]),
            new MediaCollection([$this->createMedia('invoice')]),
        ]));

        $this->expectExceptionObject(MediaException::invalidGeneratedFileName($provider::class, '1-invoice', 'invoice'));

        $provider->provide('invoice', 'pdf', null, Context::createDefaultContext());
    }

    /**
     * @param StaticEntityRepository<MediaCollection> $repository
     */
    private function createPrependingProvider(StaticEntityRepository $repository): FileNameProvider
    {
        return new class($repository) extends FileNameProvider {
            protected function getNextFileName(string $originalFileName, MediaCollection $relatedMedia, int $iteration): string
            {
                return $iteration === 0 ? $originalFileName : $iteration . '-' . $originalFileName;
            }
        };
    }

    private function createMedia(string $fileName): MediaEntity
    {
        $media = new MediaEntity();
        $media->setId(Uuid::randomHex());
        $media->setMimeType('application/pdf');
        $media->setFileExtension('pdf');
        $media->setFileName($fileName);

        return $media;
    }

    /**
     * @param StaticEntityRepository<MediaCollection> $repository
     *
     * @return list<mixed>
     */
    private function getFileNameFilters(StaticEntityRepository $repository): array
    {
        $filters = [];
        foreach ($repository->searchedCriteria as $criteria) {
            $filter = $criteria->getFilters()[0];
            static::assertInstanceOf(MultiFilter::class, $filter);
            $filters[] = $filter->getQueries()[0];
        }

        return $filters;
    }
}
