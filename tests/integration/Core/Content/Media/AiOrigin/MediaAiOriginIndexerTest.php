<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Media\AiOrigin;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\AiOrigin\MediaAiOrigin;
use Shopware\Core\Content\Media\AiOrigin\MediaAiOriginIndexer;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexerRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Indexing\EntityIndexingMessage;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal
 */
#[Package('discovery')]
class MediaAiOriginIndexerTest extends TestCase
{
    use IntegrationTestBehaviour;

    private const FIXTURES = __DIR__ . '/../fixtures/';

    public function testIsRegisteredAsIndexer(): void
    {
        static::assertInstanceOf(
            MediaAiOriginIndexer::class,
            static::getContainer()->get(EntityIndexerRegistry::class)->getIndexer(MediaAiOriginIndexer::NAME),
        );
    }

    public function testDetectsTheOriginOfImagesUploadedBefore(): void
    {
        $aiImage = $this->createStoredMedia('ai_origin_google_gemini_graswald.jpg');
        $photo = $this->createStoredMedia('shopware.jpg');
        $correctedByHand = $this->createStoredMedia('ai_origin_google_gemini_graswald.jpg', MediaAiOrigin::Modified);

        static::getContainer()->get(MediaAiOriginIndexer::class)->handle(new EntityIndexingMessage([$aiImage, $photo, $correctedByHand]));

        static::assertSame('ai_generated', $this->aiOrigin($aiImage));
        static::assertNull($this->aiOrigin($photo));
        static::assertSame('ai_modified', $this->aiOrigin($correctedByHand));
    }

    public function testIteratesOnlyMediaWithTheFileExtensionOfAFormatReader(): void
    {
        $jpeg = $this->createStoredMedia('ai_origin_google_gemini_graswald.jpg');
        $png = $this->createStoredMedia('ai_origin_stable_diffusion_comfyui.png', fileExtension: 'PNG');
        $pdf = $this->createStoredMedia('shopware.jpg', fileExtension: 'pdf');

        $indexer = static::getContainer()->get(MediaAiOriginIndexer::class);
        $iterated = [];
        $offset = null;
        while ($message = $indexer->iterate($offset)) {
            $iterated = [...$iterated, ...(array) $message->getData()];
            $offset = $message->getOffset();
        }

        static::assertContains($jpeg, $iterated);
        static::assertContains($png, $iterated);
        static::assertNotContains($pdf, $iterated);
    }

    private function createStoredMedia(string $fixture, ?MediaAiOrigin $aiOrigin = null, string $fileExtension = 'jpg'): string
    {
        $id = Uuid::randomHex();
        $path = 'media/ai-origin-indexer/' . $id . '.' . $fileExtension;
        $this->getPublicFilesystem()->write($path, (string) file_get_contents(self::FIXTURES . $fixture));

        static::getContainer()->get(Connection::class)->insert('media', [
            'id' => Uuid::fromHexToBytes($id),
            'path' => $path,
            'file_extension' => $fileExtension,
            'mime_type' => 'image/jpeg',
            'private' => 0,
            'ai_origin' => $aiOrigin?->value,
            'created_at' => '2026-01-01 00:00:00',
        ]);

        return $id;
    }

    private function aiOrigin(string $mediaId): ?string
    {
        $value = static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT `ai_origin` FROM `media` WHERE `id` = :id',
            ['id' => Uuid::fromHexToBytes($mediaId)],
        );

        return $value === false ? null : $value;
    }
}
