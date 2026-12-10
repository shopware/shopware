<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cms\Migration\App;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cms\Migration\App\CmsMigrationMappingAppValidator;
use Shopware\Core\Content\Cms\Migration\App\CmsMigrationMappingSchemaError;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingSerializer;
use Shopware\Core\Content\Cms\Migration\Mapping\CmsMigrationMappingValidator;
use Shopware\Core\Content\Cms\Migration\Mapping\YamlCmsMigrationMappingLoader;
use Shopware\Core\Framework\App\AppCollection;
use Shopware\Core\Framework\App\Manifest\Manifest;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\DataLoaderConfigSerializerProvider;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredElementCodec;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\App\StaticSourceResolver;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CmsMigrationMappingAppValidator::class)]
class CmsMigrationMappingAppValidatorTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../Mapping/_fixtures';

    public function testAcceptsAnAppWithValidMappings(): void
    {
        static::assertSame([], $this->createValidator()->validate($this->createManifest(self::FIXTURES . '/app'), Context::createDefaultContext()));
    }

    public function testAcceptsAnAppWithoutMappings(): void
    {
        static::assertSame([], $this->createValidator()->validate($this->createManifest(__DIR__ . '/does-not-exist'), Context::createDefaultContext()));
    }

    public function testReportsAnInvalidMappingAsFailingSchemaError(): void
    {
        $errors = $this->createValidator()->validate($this->createManifest(self::FIXTURES . '/invalid-app'), Context::createDefaultContext());

        static::assertCount(1, $errors);
        static::assertInstanceOf(CmsMigrationMappingSchemaError::class, $errors[0]);
        static::assertStringContainsString('invalid-app/Resources/cms-migration/text.yaml', $errors[0]->getMessage());
        static::assertStringContainsString('unknown key "plcuk"', $errors[0]->getMessage());
    }

    private function createValidator(): CmsMigrationMappingAppValidator
    {
        return new CmsMigrationMappingAppValidator(new YamlCmsMigrationMappingLoader(
            new CmsMigrationMappingValidator(new StoredElementCodec(static::createStub(DataLoaderConfigSerializerProvider::class))),
            new CmsMigrationMappingSerializer(),
            new StaticEntityRepository([new AppCollection()]),
            new StaticSourceResolver(),
            [],
            'prod',
        ));
    }

    private function createManifest(string $path): Manifest
    {
        $manifest = static::createStub(Manifest::class);
        $manifest->method('getPath')->willReturn($path);

        return $manifest;
    }
}
