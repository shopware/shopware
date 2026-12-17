<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Type\Loader;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Loader\ElementTypeNameResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Loader\ElementTypeSourceDirectory;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Loader\YamlTypeLoader;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Serialization\ElementTypeSpecificationSerializer;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(YamlTypeLoader::class)]
class YamlTypeLoaderTest extends TestCase
{
    private const BUNDLE_A_TYPES_DIR = __DIR__ . '/fixtures/bundle-a/Resources/content-system/types';

    private const PLUGIN_TYPES_DIR = __DIR__ . '/fixtures/test-plugin/Resources/content-system/types';

    private const FIXTURES_DIR = __DIR__ . '/fixtures';

    #[TestDox('returns specifications from all configured directories with their source labels')]
    public function testLoadsSpecificationsFromInjectedDirectories(): void
    {
        $loader = $this->createLoader([
            new ElementTypeSourceDirectory('bundle-a', self::BUNDLE_A_TYPES_DIR, 'Sw'),
            new ElementTypeSourceDirectory('test-plugin', self::PLUGIN_TYPES_DIR, 'TestPlugin'),
        ]);

        $definitions = $loader->load();

        static::assertCount(2, $definitions);

        $byName = [];
        foreach ($definitions as $spec) {
            $byName[$spec->name()] = $spec;
        }

        static::assertArrayHasKey('Sw:Test:Element', $byName);
        static::assertArrayHasKey('TestPlugin:Plugin:Element', $byName);
    }

    #[TestDox('returns resolved DTOs with correct name and source when loading from a single directory')]
    public function testLoadsDtosFromSingleDirectory(): void
    {
        $loader = $this->createLoader([]);

        $dtos = $loader->loadDtosFromDirectory(self::BUNDLE_A_TYPES_DIR, 'test-source', 'Sw');

        static::assertCount(1, $dtos);
        static::assertSame('Sw:Test:Element', $dtos[0]->name);
        static::assertSame('test-source', $dtos[0]->source);
    }

    #[TestDox('returns specifications with correct name and source when loading from a single directory')]
    public function testLoadsSpecificationsFromSingleDirectory(): void
    {
        $loader = $this->createLoader([]);

        $definitions = $loader->loadFromDirectory(self::BUNDLE_A_TYPES_DIR, 'test-source', 'Sw');

        static::assertCount(1, $definitions);
        static::assertSame('Sw:Test:Element', $definitions[0]->name());
        static::assertSame('test-source', $definitions[0]->source());
    }

    #[TestDox('defines grid container spacing as breakpoint-aware element properties')]
    public function testGridContainerDefinesBreakpointAwareSpacingProperties(): void
    {
        $definitions = $this->createLoader([
            new ElementTypeSourceDirectory('core', __DIR__ . '/../../../../../../../../src/Core/Framework/ContentSystem/Layout/Type/Definitions', 'Sw'),
        ])->load();

        $byName = [];
        foreach ($definitions as $definition) {
            $byName[$definition->name()] = $definition;
        }

        $containerProperties = $byName['Sw:Grid:Container']->toSchema()['properties'];

        foreach (['padding', 'margin'] as $spacingProperty) {
            static::assertSame(['string', 'object'], $containerProperties[$spacingProperty]['type']);
            $adminUi = self::adminUi($containerProperties[$spacingProperty]);
            static::assertSame('box-spacing', $adminUi['component']);
            static::assertTrue($adminUi['breakpointAware']);
            static::assertIsArray($containerProperties[$spacingProperty]['properties']);
            static::assertSame(
                ['xs', 'sm', 'md', 'lg', 'xl', 'xxl'],
                array_keys($containerProperties[$spacingProperty]['properties']),
            );
        }

        static::assertIsArray($containerProperties['padding']['properties']);
        foreach ($containerProperties['padding']['properties'] as $breakpoint) {
            static::assertNull($breakpoint['default']);
        }

        static::assertIsArray($containerProperties['margin']['properties']);
        foreach ($containerProperties['margin']['properties'] as $breakpoint) {
            static::assertSame('0 0 24px 0', $breakpoint['default']);
        }

        foreach (['align', 'alignContent', 'justify', 'justifyContent'] as $alignmentProperty) {
            static::assertIsArray($containerProperties[$alignmentProperty]['enum']);
            static::assertContains('normal', $containerProperties[$alignmentProperty]['enum']);
            $options = self::adminUi($containerProperties[$alignmentProperty])['props']['options'];
            static::assertContains('normal', array_column($options, 'value'));
        }
        static::assertSame('select', self::adminUi($containerProperties['alignContent'])['component']);
        static::assertSame('select', self::adminUi($containerProperties['justifyContent'])['component']);

        $expectedPanels = [
            'mode' => 'general',
            'itemMinWidth' => 'general',
            'gridLayout' => 'general',
            'fullWidth' => 'general',
            'gap' => 'spacing',
            'maxWidth' => 'spacing',
            'padding' => 'spacing',
            'margin' => 'spacing',
            'align' => 'alignment',
            'alignContent' => 'alignment',
            'justify' => 'alignment',
            'justifyContent' => 'alignment',
            'border' => 'border',
            'borderVariant' => 'border',
            'borderFullWidth' => 'border',
            'borderRadius' => 'border',
            'backgroundOpacity' => 'background',
            'shadowOffsetX' => 'shadow',
            'shadowOffsetY' => 'shadow',
            'shadowSpread' => 'shadow',
            'shadowBlur' => 'shadow',
            'shadowOpacity' => 'shadow',
            'shadowInset' => 'shadow',
            'shadowColor' => 'shadow',
            'backgroundColor' => 'background',
            'backgroundImage' => 'background',
            'backgroundImageMode' => 'background',
            'backgroundFullWidth' => 'background',
        ];

        foreach ($expectedPanels as $property => $panel) {
            static::assertSame($panel, self::adminUi($containerProperties[$property])['panel']);
        }

        $backgroundOpacityUi = self::adminUi($containerProperties['backgroundOpacity']);
        static::assertSame('slider', $backgroundOpacityUi['component']);
        static::assertIsArray($backgroundOpacityUi['props']);
        static::assertSame([0, 100, 1], array_values($backgroundOpacityUi['props']));
        static::assertSame('auto', $containerProperties['backgroundImageMode']['default']);
        static::assertSame(['auto', 'cover', 'contain'], $containerProperties['backgroundImageMode']['enum']);
        static::assertSame('select', self::adminUi($containerProperties['backgroundImageMode'])['component']);
        static::assertSame(['0', '4px', '8px', '16px', '50%'], $containerProperties['borderRadius']['enum']);
        static::assertSame('radio-panel', self::adminUi($containerProperties['borderRadius'])['component']);

        foreach (['shadowOffsetX', 'shadowOffsetY', 'shadowSpread', 'shadowBlur', 'shadowOpacity'] as $shadowProperty) {
            static::assertSame('slider', self::adminUi($containerProperties[$shadowProperty])['component']);
        }

        static::assertSame('color', self::adminUi($containerProperties['shadowColor'])['component']);
        static::assertFalse($containerProperties['shadowInset']['default']);
    }

    #[TestDox('declares variant selection product as mappable with the current product as its default mapping')]
    public function testVariantSelectionProductCanBeMapped(): void
    {
        $definitions = $this->createLoader([
            new ElementTypeSourceDirectory('core', __DIR__ . '/../../../../../../../../src/Core/Framework/ContentSystem/Layout/Type/Definitions', 'Sw'),
        ])->load();

        $byName = [];
        foreach ($definitions as $definition) {
            $byName[$definition->name()] = $definition;
        }

        $product = $byName['Sw:Product:VariantSelection']->toSchema()['properties']['product'];

        static::assertTrue($product['mappable']);
        static::assertSame(['type' => 'root', 'id' => 'product'], $product['defaultMapping']);
        static::assertSame('entity-single-select', self::adminUi($product)['component']);
        static::assertSame('product', self::adminUi($product)['entity']);
    }

    #[TestDox('returns the directory\'s specifications keyed by their resolved type name, the overlay shape')]
    public function testLoadsOverlayKeyedByResolvedTypeName(): void
    {
        $overlay = $this->createLoader([])->loadOverlayFromDirectory(self::FIXTURES_DIR . '/overlay', 'test-source', 'Sw');

        static::assertCount(2, $overlay);
        static::assertArrayHasKey('Sw:Button', $overlay);
        static::assertArrayHasKey('Sw:Card', $overlay);
        static::assertSame('Sw:Button', $overlay['Sw:Button']->name());
        static::assertSame('Sw:Card', $overlay['Sw:Card']->name());
    }

    #[TestDox('returns empty array when no directories are injected')]
    public function testReturnsEmptyArrayWhenNoDirectoriesInjected(): void
    {
        $loader = $this->createLoader([]);

        static::assertSame([], $loader->load());
    }

    #[TestDox('returns empty array for non-existent directory path')]
    public function testReturnsEmptyArrayForNonExistentDirectory(): void
    {
        $loader = $this->createLoader([
            new ElementTypeSourceDirectory('missing', '/path/that/does/not/exist', 'X'),
        ]);

        static::assertSame([], $loader->load());
    }

    #[TestDox('returns empty array for directory without matching files')]
    public function testReturnsEmptyArrayForDirectoryWithoutYamlFiles(): void
    {
        $loader = $this->createLoader([
            new ElementTypeSourceDirectory('empty', self::FIXTURES_DIR . '/empty', 'X'),
        ]);

        static::assertSame([], $loader->load());
    }

    #[TestDox('throws duplicate exception when the same type name exists in two different directories')]
    public function testThrowsForCrossDirectoryDuplicateTypeName(): void
    {
        $dirA = self::FIXTURES_DIR . '/cross-directory-duplicate/dir-a';
        $dirB = self::FIXTURES_DIR . '/cross-directory-duplicate/dir-b';

        $loader = $this->createLoader([
            new ElementTypeSourceDirectory('source-a', $dirA, 'Sw'),
            new ElementTypeSourceDirectory('source-b', $dirB, 'Sw'),
        ]);

        $this->expectExceptionObject(
            ContentSystemException::elementTypeDuplicate('Sw:Dup', 'source-a', 'source-b')
        );
        $loader->load();
    }

    #[TestDox('throws duplicate exception when yaml and yml files resolve to the same type name')]
    public function testThrowsForDuplicateTypeNamesInSameDirectory(): void
    {
        $loader = $this->createLoader([
            new ElementTypeSourceDirectory('source', self::FIXTURES_DIR . '/same-directory-duplicate', 'Sw'),
        ]);

        $this->expectExceptionObject(
            ContentSystemException::elementTypeDuplicate('Sw:Button', 'button.yaml', 'button.yml')
        );
        $loader->load();
    }

    #[TestDox('throws when file contains unparsable content')]
    public function testThrowsForUnparsableFileContent(): void
    {
        $directory = self::FIXTURES_DIR . '/unparsable';

        $loader = $this->createLoader([
            new ElementTypeSourceDirectory('source', $directory, 'Sw'),
        ]);

        // Parse message varies by Symfony version, so assert file path + error prefix
        $this->expectException(ContentSystemException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote($directory . '/bad.yaml', '/') . '/');
        $loader->load();
    }

    #[TestDox('throws when file content is scalar instead of a map')]
    public function testThrowsWhenFileContentIsScalar(): void
    {
        $directory = self::FIXTURES_DIR . '/scalar';

        $loader = $this->createLoader([
            new ElementTypeSourceDirectory('source', $directory, 'Sw'),
        ]);

        $this->expectExceptionObject(
            ContentSystemException::elementTypeLoadFailed(
                $directory . '/scalar.yaml',
                'YAML file must contain an array/map, got string'
            )
        );
        $loader->load();
    }

    #[DataProvider('malformedSchemaProvider')]
    public function testWrapsDeserializationFailuresWithFileContext(string $fixture): void
    {
        $directory = self::FIXTURES_DIR . '/malformed-schema/' . $fixture;
        $file = $directory . '/nested/invalid.yaml';

        try {
            $this->createLoader([new ElementTypeSourceDirectory('source', $directory, 'Sw')])->load();
            static::fail('Expected the invalid schema to abort the load.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::ELEMENT_TYPE_LOAD_FAILED, $exception->getErrorCode());
            static::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $exception->getStatusCode());
            static::assertInstanceOf(\TypeError::class, $exception->getPrevious());
            static::assertStringContainsString($file, $exception->getMessage());
            static::assertStringContainsString('Invalid schema: ' . $exception->getPrevious()->getMessage(), $exception->getMessage());
        }
    }

    /**
     * Each case names a fixture directory under fixtures/malformed-schema holding nested/invalid.yaml.
     *
     * @return iterable<string, array{string}>
     */
    public static function malformedSchemaProvider(): iterable
    {
        yield 'string items' => ['string-items'];
        yield 'integer items' => ['integer-items'];
        yield 'nested items' => ['nested-items'];
        yield 'typed DTO field' => ['typed-dto-field'];
    }

    public function testNullItemsStillFailsSemanticValidation(): void
    {
        try {
            $this->createLoader([new ElementTypeSourceDirectory('source', self::FIXTURES_DIR . '/null-items', 'Sw')])->load();
            static::fail('Expected the invalid type definition to abort the load.');
        } catch (ContentSystemException $exception) {
            static::assertSame(ContentSystemException::ELEMENT_TYPE_LOAD_FAILED, $exception->getErrorCode());
            static::assertNull($exception->getPrevious());
            static::assertStringContainsString('items', $exception->getMessage());
        }
    }

    #[TestDox('throws batch validation exception when files have violations')]
    public function testThrowsForValidationViolations(): void
    {
        $loader = $this->createLoader([
            new ElementTypeSourceDirectory('source', self::FIXTURES_DIR . '/validation-violations', 'Sw'),
        ]);

        try {
            $loader->load();
            static::fail('Expected the invalid type definition to abort the load.');
        } catch (ContentSystemException $exception) {
            static::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $exception->getStatusCode());
            static::assertSame(ContentSystemException::ELEMENT_TYPE_LOAD_FAILED, $exception->getErrorCode());
            static::assertMatchesRegularExpression('/types\[Sw:Invalid\]\.label/', $exception->getMessage());
        }
    }

    #[TestDox('aborts the load when meta.previewProperty names no declared property')]
    public function testRejectsPreviewPropertyNamingNoDeclaredProperty(): void
    {
        $yaml = "meta:\n  label: \"Tab\"\n  description: \"A tab.\"\n  previewProperty: headline";
        file_put_contents($this->tempDir . '/tab.yaml', $yaml);

        $loader = $this->createLoader([
            new ElementTypeSourceDirectory('source', $this->tempDir, 'Sw'),
        ]);

        $this->expectExceptionObject(ContentSystemException::elementTypeLoadFailed(
            $this->tempDir,
            'types[Sw:Tab].previewProperty: previewProperty "headline" names no declared property',
        ));

        $loader->load();
    }

    #[TestDox('batch validation reports violations from multiple invalid files')]
    public function testBatchValidationReportsMultipleFiles(): void
    {
        $loader = $this->createLoader([
            new ElementTypeSourceDirectory('source', self::FIXTURES_DIR . '/batch-validation', 'Sw'),
        ]);

        $this->expectException(ContentSystemException::class);
        $this->expectExceptionMessageMatches('/(?=.*types\[Sw:A:InvalidA\])(?=.*types\[Sw:B:InvalidB\])/s');
        $loader->load();
    }

    /**
     * @param array<string, mixed> $property
     *
     * @return array<mixed>
     */
    private static function adminUi(array $property): array
    {
        static::assertIsArray($property['adminUI']);

        return $property['adminUI'];
    }

    /**
     * @param list<ElementTypeSourceDirectory> $directories
     */
    private function createLoader(array $directories): YamlTypeLoader
    {
        return new YamlTypeLoader(
            new ElementTypeSpecificationSerializer(),
            Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
            new ElementTypeNameResolver(),
            $directories,
        );
    }
}
