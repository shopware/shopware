<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Product\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\Upload\MediaFileExtensionListProvider;
use Shopware\Core\Content\Product\Aggregate\ProductDocument\ProductDocumentConfig;
use Shopware\Core\Content\Product\Api\ProductActionController;
use Shopware\Core\Content\Product\Events\ProductDocumentAllowedExtensionsEvent;
use Shopware\Core\Content\Product\ProductTypeRegistry;
use Shopware\Core\Content\Product\Util\VariantCombinationLoader;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
#[Package('inventory')]
#[CoversClass(ProductActionController::class)]
class ProductActionControllerTest extends TestCase
{
    private EventDispatcher $eventDispatcher;

    protected function setUp(): void
    {
        $this->eventDispatcher = new EventDispatcher();
    }

    public function testDocumentUploadSettingsReturnTheConfiguredFileSize(): void
    {
        static::assertSame(1024, $this->getDocumentUploadSettings()['maxFileSize']);
    }

    public function testDocumentUploadSettingsDispatchTheFileTypesEventOnlyOnce(): void
    {
        $dispatchCount = 0;
        $this->eventDispatcher->addListener(ProductDocumentAllowedExtensionsEvent::class, static function (ProductDocumentAllowedExtensionsEvent $event) use (&$dispatchCount): void {
            ++$dispatchCount;
            $event->setAllowedExtensions(['pdf']);
        });

        $settings = $this->getDocumentUploadSettings();

        static::assertSame(1, $dispatchCount);
        static::assertSame(['pdf'], $settings['allowedExtensions']);
        static::assertSame(['pdf'], array_keys($settings['allowedMimeTypesByExtension']));
    }

    public function testDocumentUploadSettingsReturnNumericFileTypesAsStrings(): void
    {
        $this->eventDispatcher->addListener(ProductDocumentAllowedExtensionsEvent::class, static function (ProductDocumentAllowedExtensionsEvent $event): void {
            $event->setAllowedExtensions(['pdf', '264']);
        });

        $settings = $this->getDocumentUploadSettings();

        static::assertSame(['pdf', '264'], $settings['allowedExtensions']);
    }

    /**
     * @return array<string, mixed>
     */
    private function getDocumentUploadSettings(): array
    {
        $controller = new ProductActionController(
            static::createStub(VariantCombinationLoader::class),
            new ProductTypeRegistry([]),
            new ProductDocumentConfig($this->eventDispatcher, ['pdf', 'docx'], 1024, new MediaFileExtensionListProvider($this->eventDispatcher, ['pdf', 'docx', '264'], [])),
        );

        $settings = json_decode((string) $controller->getDocumentUploadSettings(Context::createDefaultContext())->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertIsArray($settings);

        return $settings;
    }
}
