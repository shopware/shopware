<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\File\FileFetcher;
use Shopware\Core\Content\Media\File\FileLoader;
use Shopware\Core\Content\Media\File\FileSaver;
use Shopware\Core\Content\Media\File\MediaFile;
use Shopware\Core\Content\Media\MediaAiOrigin;
use Shopware\Core\Content\Media\MediaException;
use Shopware\Core\Content\Media\MediaService;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(MediaService::class)]
class MediaServiceTest extends TestCase
{
    /**
     * @param array<string, string> $query
     */
    #[DataProvider('aiOriginProvider')]
    public function testFetchedFileHasTheAiOriginOfTheRequest(array $query, ?MediaAiOrigin $expected): void
    {
        $fileFetcher = static::createStub(FileFetcher::class);
        $fileFetcher->method('fetchRequestData')->willReturn(new MediaFile('/tmp/foo', 'image/png', 'png', 1000));

        $mediaFile = $this->createMediaService($fileFetcher)->fetchFile(new Request($query), '/tmp/foo');

        static::assertSame($expected, $mediaFile->getAiOrigin());
    }

    public static function aiOriginProvider(): \Generator
    {
        yield 'AI-generated' => [['aiOrigin' => 'ai_generated'], MediaAiOrigin::Generated];
        yield 'AI-modified' => [['aiOrigin' => 'ai_modified'], MediaAiOrigin::Modified];
        yield 'no value' => [[], null];
    }

    #[DataProvider('invalidAiOriginProvider')]
    public function testFetchingAFileRejectsAnInvalidAiOrigin(string $aiOrigin): void
    {
        $fileFetcher = $this->createMock(FileFetcher::class);
        $fileFetcher->expects($this->never())->method('fetchRequestData');

        $this->expectExceptionObject(MediaException::invalidRequestParameter('aiOrigin'));

        $this->createMediaService($fileFetcher)->fetchFile(new Request(['aiOrigin' => $aiOrigin]), '/tmp/foo');
    }

    public static function invalidAiOriginProvider(): \Generator
    {
        yield 'empty value' => [''];
        yield 'unknown value' => ['yes'];
        yield 'wrong case' => ['AI_GENERATED'];
    }

    private function createMediaService(FileFetcher $fileFetcher): MediaService
    {
        return new MediaService(
            static::createStub(EntityRepository::class),
            static::createStub(EntityRepository::class),
            static::createStub(FileLoader::class),
            static::createStub(FileSaver::class),
            $fileFetcher,
        );
    }
}
