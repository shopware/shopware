<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Element\Style\Loader;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\Loader\StyleOptionSourceDirectory;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\Loader\YamlStyleOptionLoader;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Style\Serialization\StyleOptionSpecificationSerializer;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(YamlStyleOptionLoader::class)]
class YamlStyleOptionLoaderTest extends TestCase
{
    private const FIXTURES_DIR = __DIR__ . '/_fixtures';

    #[TestDox('derives the wire-key name from the filename and keeps the source label')]
    public function testLoadsOptionsWithNameFromFilename(): void
    {
        $loader = $this->createLoader([new StyleOptionSourceDirectory('core', self::FIXTURES_DIR . '/name-from-filename')]);

        $options = $loader->load();

        static::assertCount(1, $options);
        static::assertSame('col-span', $options[0]->name());
        static::assertSame('core', $options[0]->source());
        static::assertSame('integer', $options[0]->valueType()->type());
    }

    #[TestDox('validates all shipped core style option definitions against declaration constraints')]
    public function testShippedCoreDefinitionsValidate(): void
    {
        // An out-of-bounds advisory default in a shipped core definition now fails at load.
        $coreDir = __DIR__ . '/../../../../../../../../../src/Core/Framework/ContentSystem/Layout/Element/Style/Definitions';

        $options = $this->createLoader([new StyleOptionSourceDirectory('core', $coreDir)])->load();

        static::assertCount(3, $options);
    }

    #[TestDox('returns an empty array for a non-existent directory')]
    public function testReturnsEmptyForMissingDirectory(): void
    {
        $loader = $this->createLoader([new StyleOptionSourceDirectory('core', '/path/does/not/exist')]);

        static::assertSame([], $loader->load());
    }

    #[TestDox('returns an empty array for a directory that exists but holds no YAML files')]
    public function testReturnsEmptyForDirectoryWithoutYaml(): void
    {
        $loader = $this->createLoader([new StyleOptionSourceDirectory('core', self::FIXTURES_DIR . '/without-yaml')]);

        static::assertSame([], $loader->load());
    }

    #[TestDox('rejects a filename that is not a valid kebab-case wire key')]
    public function testRejectsInvalidFilename(): void
    {
        $loader = $this->createLoader([new StyleOptionSourceDirectory('core', self::FIXTURES_DIR . '/invalid-filename')]);

        $this->expectExceptionObject(ContentSystemException::styleOptionInvalidFilename('Col_Span', 'Col_Span.yaml'));

        $loader->load();
    }

    #[TestDox('rejects an all-numeric filename that would coerce to an int array key on read')]
    public function testRejectsAllNumericFilename(): void
    {
        $loader = $this->createLoader([new StyleOptionSourceDirectory('core', self::FIXTURES_DIR . '/all-numeric-filename')]);

        $this->expectExceptionObject(ContentSystemException::styleOptionInvalidFilename('123', '123.yaml'));

        $loader->load();
    }

    #[TestDox('fails hard on a cross-directory duplicate option name, naming both sources')]
    public function testFailsOnCrossDirectoryDuplicate(): void
    {
        $loader = $this->createLoader([
            new StyleOptionSourceDirectory('source-a', self::FIXTURES_DIR . '/cross-directory-duplicate/a'),
            new StyleOptionSourceDirectory('source-b', self::FIXTURES_DIR . '/cross-directory-duplicate/b'),
        ]);

        $this->expectExceptionObject(ContentSystemException::styleOptionDuplicate('col-span', 'source-a', 'source-b'));

        $loader->load();
    }

    #[TestDox('fails hard when yaml and yml files in one directory resolve to the same name')]
    public function testFailsOnWithinDirectoryDuplicate(): void
    {
        $loader = $this->createLoader([new StyleOptionSourceDirectory('core', self::FIXTURES_DIR . '/within-directory-duplicate')]);

        $this->expectExceptionObject(ContentSystemException::styleOptionDuplicate('col-span', 'col-span.yaml', 'col-span.yml'));

        $loader->load();
    }

    #[TestDox('fails hard on unparsable YAML, surfacing the file path')]
    public function testFailsOnUnparsableYaml(): void
    {
        $directory = self::FIXTURES_DIR . '/unparsable-yaml';

        $loader = $this->createLoader([new StyleOptionSourceDirectory('core', $directory)]);

        $this->expectException(ContentSystemException::class);
        $this->expectExceptionMessageMatches('/' . preg_quote($directory . '/broken.yaml', '/') . '/');

        $loader->load();
    }

    #[TestDox('fails hard when the file body is a scalar rather than a map')]
    public function testFailsOnScalarBody(): void
    {
        $directory = self::FIXTURES_DIR . '/scalar-body';

        $loader = $this->createLoader([new StyleOptionSourceDirectory('core', $directory)]);

        $this->expectExceptionObject(
            ContentSystemException::styleOptionLoadFailed(
                $directory . '/scalar.yaml',
                'YAML file must contain an array/map, got string'
            )
        );

        $loader->load();
    }

    #[TestDox('fails batch validation when an option declaration is malformed, naming the option path')]
    public function testFailsValidationForMalformedOption(): void
    {
        $loader = $this->createLoader([new StyleOptionSourceDirectory('core', self::FIXTURES_DIR . '/malformed-option')]);

        try {
            $loader->load();
            static::fail('Expected the invalid style option definition to abort the load.');
        } catch (ContentSystemException $exception) {
            static::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $exception->getStatusCode());
            static::assertSame(ContentSystemException::STYLE_OPTION_LOAD_FAILED, $exception->getErrorCode());
            static::assertMatchesRegularExpression('/options\[broken-option\]\.type/', $exception->getMessage());
        }
    }

    #[TestDox('fails batch validation when a declaration carries an unknown kind, naming the option path')]
    public function testFailsValidationForUnknownKind(): void
    {
        $loader = $this->createLoader([new StyleOptionSourceDirectory('core', self::FIXTURES_DIR . '/unknown-kind')]);

        $this->expectException(ContentSystemException::class);
        $this->expectExceptionMessageMatches('/options\[bad-kind\]\.kind/');

        $loader->load();
    }

    #[TestDox('loads a declaration whose kind is box-spacing')]
    public function testLoadsBoxSpacingKind(): void
    {
        $options = $this->createLoader([new StyleOptionSourceDirectory('core', self::FIXTURES_DIR . '/box-spacing-kind')])->load();

        static::assertCount(1, $options);
        static::assertSame('box-spacing', $options[0]->kind());
    }

    /**
     * @param list<StyleOptionSourceDirectory> $directories
     */
    private function createLoader(array $directories): YamlStyleOptionLoader
    {
        return new YamlStyleOptionLoader(
            new StyleOptionSpecificationSerializer(),
            Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
            $directories,
        );
    }
}
