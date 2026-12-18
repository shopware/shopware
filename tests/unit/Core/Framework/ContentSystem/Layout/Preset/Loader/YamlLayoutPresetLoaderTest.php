<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Preset\Loader;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Loader\LayoutPresetNameResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Loader\LayoutPresetSourceDirectory;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Loader\YamlLayoutPresetLoader;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Serialization\LayoutPresetSpecificationSerializer;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationListValidator;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationPathRule;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(YamlLayoutPresetLoader::class)]
class YamlLayoutPresetLoaderTest extends TestCase
{
    private const FIXTURES_DIR = __DIR__ . '/_fixtures';

    #[TestDox('derives each preset id from its filename and the source prefix')]
    public function testLoadDerivesIdsFromFilenames(): void
    {
        $loader = $this->loader([new LayoutPresetSourceDirectory('core', self::FIXTURES_DIR . '/ids-from-filenames', 'Sw')]);

        $ids = array_keys($loader->load());
        sort($ids);

        static::assertSame(['Sw:Media', 'Sw:TextBlock'], $ids);
    }

    public function testLoadsCategoryPriorityAndIllustration(): void
    {
        $dtos = $this->loader()->loadDtosFromDirectory(self::FIXTURES_DIR . '/category-priority-illustration', 'core', 'Sw');

        static::assertSame(['Sw:TextBlock'], array_keys($dtos));
        static::assertSame('content', $dtos['Sw:TextBlock']->category);
        static::assertSame(100, $dtos['Sw:TextBlock']->priority);
        static::assertSame('preset-media-and-text', $dtos['Sw:TextBlock']->illustration);
    }

    public function testRejectsBlankCategory(): void
    {
        $this->assertLoadFailsWith(self::FIXTURES_DIR . '/blank-category', ContentSystemException::LAYOUT_PRESETS_INVALID);
    }

    #[TestDox('loads the declared root associations in their order, as the list the preset declares')]
    public function testLoadsRootAssociations(): void
    {
        $dtos = $this->loader()->loadDtosFromDirectory(self::FIXTURES_DIR . '/root-associations', 'core', 'Sw');

        static::assertSame(['manufacturer.media', 'properties.group'], $dtos['Sw:TextBlock']->rootAssociations);
    }

    #[TestDox('loads a well-formed root association that names no association, as the loader checks shape only')]
    public function testLoadsAWellFormedRootAssociationThatResolvesToNothing(): void
    {
        $dtos = $this->loader()->loadDtosFromDirectory(self::FIXTURES_DIR . '/root-associations', 'core', 'Sw');

        static::assertSame(['noSuchAssociation.media'], $dtos['Sw:UnresolvableAssociation']->rootAssociations);
    }

    #[TestDox('fails the load when a root association is not of path shape')]
    public function testRejectsAMalformedRootAssociation(): void
    {
        $this->assertLoadFailsWith(self::FIXTURES_DIR . '/malformed-root-association', ContentSystemException::LAYOUT_PRESETS_INVALID);
    }

    #[TestDox('fails the load when the root associations are a map with keys instead of a list')]
    public function testRejectsRootAssociationsThatAreAMap(): void
    {
        $this->assertLoadFailsWith(self::FIXTURES_DIR . '/map-root-associations', ContentSystemException::LAYOUT_PRESETS_INVALID);
    }

    #[TestDox('fails the load when the declaration omits the root associations')]
    public function testRejectsAnOmittedRootAssociationList(): void
    {
        $this->assertLoadFailsWith(self::FIXTURES_DIR . '/omitted-root-associations', ContentSystemException::LAYOUT_PRESETS_INVALID);
    }

    #[TestDox('returns an empty array for a directory that does not exist')]
    public function testMissingDirectoryReturnsEmpty(): void
    {
        static::assertSame([], $this->loader()->loadDtosFromDirectory(self::FIXTURES_DIR . '/nope', 'core', 'Sw'));
    }

    #[TestDox('loads the validated dtos keyed by derived id without compiling')]
    public function testLoadDtosFromDirectory(): void
    {
        $dtos = $this->loader()->loadDtosFromDirectory(self::FIXTURES_DIR . '/single-preset', 'core', 'Sw');

        static::assertArrayHasKey('Sw:TextBlock', $dtos);
        static::assertSame('Text block', $dtos['Sw:TextBlock']->name);
    }

    #[TestDox('throws when a yaml and yml file in the same directory resolve to the same id')]
    public function testDuplicateIdInDirectoryThrows(): void
    {
        $this->expectExceptionObject(ContentSystemException::layoutPresetDuplicate('Sw:TextBlock'));
        $this->loader()->loadDtosFromDirectory(self::FIXTURES_DIR . '/duplicate-in-directory', 'core', 'Sw');
    }

    #[TestDox('throws when two directories provide the same preset id')]
    public function testDuplicateIdAcrossDirectoriesThrows(): void
    {
        $loader = $this->loader([
            new LayoutPresetSourceDirectory('core', self::FIXTURES_DIR . '/duplicate-across-directories/a', 'Sw'),
            new LayoutPresetSourceDirectory('core', self::FIXTURES_DIR . '/duplicate-across-directories/b', 'Sw'),
        ]);

        $this->expectExceptionObject(ContentSystemException::layoutPresetDuplicate('Sw:TextBlock'));
        $loader->load();
    }

    #[TestDox('rejects a filename that is not kebab-case')]
    public function testInvalidFilenameThrows(): void
    {
        $this->assertLoadFailsWith(self::FIXTURES_DIR . '/invalid-filename', ContentSystemException::LAYOUT_PRESET_INVALID_FILENAME);
    }

    #[TestDox('reports a validation failure across the directory collection')]
    public function testInvalidPresetThrows(): void
    {
        $this->assertLoadFailsWith(self::FIXTURES_DIR . '/invalid-preset', ContentSystemException::LAYOUT_PRESETS_INVALID);
    }

    #[TestDox('rejects a layout that is not a list')]
    public function testNonListLayoutThrows(): void
    {
        $this->assertLoadFailsWith(self::FIXTURES_DIR . '/non-list-layout', ContentSystemException::LAYOUT_PRESETS_INVALID);
    }

    #[TestDox('fails hard on malformed YAML, naming the file')]
    public function testInvalidYamlThrows(): void
    {
        $this->assertLoadFailsWith(self::FIXTURES_DIR . '/invalid-yaml', ContentSystemException::LAYOUT_PRESET_LOAD_FAILED);
    }

    private function assertLoadFailsWith(string $directory, string $errorCode): void
    {
        try {
            $this->loader()->loadDtosFromDirectory($directory, 'core', 'Sw');
            static::fail('Expected a ContentSystemException.');
        } catch (ContentSystemException $e) {
            static::assertSame($errorCode, $e->getErrorCode());
        }
    }

    /**
     * @param list<LayoutPresetSourceDirectory> $directories
     */
    private function loader(array $directories = []): YamlLayoutPresetLoader
    {
        return new YamlLayoutPresetLoader(
            new LayoutPresetSpecificationSerializer(),
            $this->validator(),
            new LayoutPresetNameResolver(),
            $directories,
        );
    }

    private function validator(): ValidatorInterface
    {
        return Validation::createValidatorBuilder()->enableAttributeMapping()->setConstraintValidatorFactory(new ConstraintValidatorFactory([RootAssociationListValidator::class => new RootAssociationListValidator(new RootAssociationPathRule())]))->getValidator();
    }
}
