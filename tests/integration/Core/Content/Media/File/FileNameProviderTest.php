<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Media\File;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\File\FileNameProvider;
use Shopware\Core\Content\Test\Media\MediaFixtures;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('discovery')]
class FileNameProviderTest extends TestCase
{
    use IntegrationTestBehaviour;
    use MediaFixtures;

    private FileNameProvider $nameProvider;

    private Context $context;

    protected function setUp(): void
    {
        $this->nameProvider = static::getContainer()->get(FileNameProvider::class);

        $this->context = Context::createDefaultContext();

        $this->setFixtureContext($this->context);
    }

    public function testItReturnsOriginalName(): void
    {
        $media = $this->getEmptyMedia();
        $original = 'test';

        $new = $this->nameProvider->provide($original, 'png', $media->getId(), $this->context);

        static::assertSame($original, $new);
    }

    public function testItGeneratesNewName(): void
    {
        $existing = $this->getJpg();

        $existingFileName = $existing->getFileName();
        static::assertIsString($existingFileName);

        $existingFileExtension = $existing->getFileExtension();
        static::assertIsString($existingFileExtension);

        $media = $this->getEmptyMedia();

        $new = $this->nameProvider->provide(
            $existingFileName,
            $existingFileExtension,
            $media->getId(),
            $this->context
        );

        static::assertSame($existingFileName . '_(1)', $new);
    }

    public function testItReturnsOriginalNameOnNewExtension(): void
    {
        $existingFileName = $this->getJpg()->getFileName();
        static::assertIsString($existingFileName);

        $media = $this->getEmptyMedia();

        $new = $this->nameProvider->provide(
            $existingFileName,
            'png',
            $media->getId(),
            $this->context
        );

        static::assertSame($existingFileName, $new);
    }

    public function testItGeneratesNewNameWithoutMediaEntity(): void
    {
        $existing = $this->getJpg();

        $existingFileName = $existing->getFileName();
        static::assertIsString($existingFileName);

        $existingFileExtension = $existing->getFileExtension();
        static::assertIsString($existingFileExtension);

        $new = $this->nameProvider->provide(
            $existingFileName,
            $existingFileExtension,
            null,
            $this->context
        );

        static::assertSame($existingFileName . '_(1)', $new);
    }

    public function testItSkipsEveryTakenName(): void
    {
        $existing = $this->getJpg();

        $existingFileName = $existing->getFileName();
        static::assertIsString($existingFileName);

        static::getContainer()->get('media.repository')->create([
            [
                'id' => Uuid::randomHex(),
                'mimeType' => 'image/jpg',
                'fileExtension' => 'jpg',
                'fileName' => $existingFileName . '_(1)',
            ],
        ], $this->context);

        $new = $this->nameProvider->provide($existingFileName, 'jpg', null, $this->context);

        static::assertSame($existingFileName . '_(2)', $new);
    }
}
