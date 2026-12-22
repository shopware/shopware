<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Binding\Loader;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Framework\ContentSystem\Binding\DefaultBindingSpecificationSynthesizer;
use Shopware\Core\Framework\ContentSystem\Binding\Loader\YamlBindingSpecificationLoader;
use Shopware\Core\Framework\ContentSystem\Binding\Serialization\BindingSpecificationCanonicalizer;
use Shopware\Core\Framework\ContentSystem\Binding\Serialization\BindingSpecificationSerializer;
use Shopware\Core\Framework\ContentSystem\Binding\Specification\BindingSpecification;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Loader\ElementTypeNameResolver;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Loader\ElementTypeSourceDirectory;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\ContentSystemElementTypeSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\CopilotSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\PropertySpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\PropertyType;
use Shopware\Core\Framework\ContentSystem\Schema\AbstractContentSystemDataLoaderMapResolver;
use Shopware\Core\Framework\ContentSystem\Schema\ContentSystemDataLoaderMap;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\Entity\SalesChannelDefinitionInstanceRegistry;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(YamlBindingSpecificationLoader::class)]
class YamlBindingSpecificationLoaderTest extends TestCase
{
    private const FIXTURES_DIR = __DIR__ . '/_fixtures';

    #[TestDox('loads an inline binding whose implicit type is resolved from the file path and directory prefix')]
    public function testLoadsInlineBindingWithImplicitTypeFromPathAndPrefix(): void
    {
        // A file media/image.yaml under prefix "Sw" yields type "Sw:Media:Image" (ElementTypeNameResolver's
        // kebab-to-PascalCase, colon-joined, prefixed rule).
        $loader = $this->createLoader([new ElementTypeSourceDirectory('core', self::FIXTURES_DIR . '/implicit-type-from-path', 'Sw')]);

        $specifications = $loader->load();

        static::assertCount(1, $specifications);
        static::assertSame('image-binding', $specifications[0]->id());
        static::assertSame('Sw:Media:Image', $specifications[0]->type());
        static::assertSame('core', $specifications[0]->source());
    }

    #[TestDox('allows two different sources to each ship the same bare id without throwing')]
    public function testAllowsSameBareIdAcrossDifferentSources(): void
    {
        $loader = $this->createLoader([
            new ElementTypeSourceDirectory('source-a', self::FIXTURES_DIR . '/same-id-across-sources/a', 'Sw'),
            new ElementTypeSourceDirectory('source-b', self::FIXTURES_DIR . '/same-id-across-sources/b', 'Sw'),
        ]);

        $specifications = $loader->load();

        static::assertCount(2, $specifications);
        static::assertSame(['source-a', 'source-b'], array_map(static fn (BindingSpecification $specification): string => $specification->source(), $specifications));
    }

    #[TestDox('skips an element-type file that carries no bindings section')]
    public function testSkipsTypeFileWithoutBindingsSection(): void
    {
        $loader = $this->createLoader([new ElementTypeSourceDirectory('core', self::FIXTURES_DIR . '/without-bindings-section', 'Sw')]);

        static::assertSame([], $loader->load());
    }

    #[TestDox('returns an empty array for a non-existent directory')]
    public function testReturnsEmptyForMissingDirectory(): void
    {
        $loader = $this->createLoader([new ElementTypeSourceDirectory('core', '/path/does/not/exist', 'Sw')]);

        static::assertSame([], $loader->load());
    }

    #[TestDox('returns an empty array for a directory that exists but holds no YAML files')]
    public function testReturnsEmptyForDirectoryWithoutYaml(): void
    {
        $loader = $this->createLoader([new ElementTypeSourceDirectory('core', self::FIXTURES_DIR . '/without-yaml', 'Sw')]);

        static::assertSame([], $loader->load());
    }

    #[TestDox('loads an inline id at exactly the maximum length of 255 characters')]
    public function testLoadsIdAtExactlyMaxLength(): void
    {
        $id = str_repeat('a', 255);

        $loader = $this->createLoader([new ElementTypeSourceDirectory('core', self::FIXTURES_DIR . '/id-at-max-length', 'Sw')]);

        $specifications = $loader->load();

        static::assertCount(1, $specifications);
        static::assertSame($id, $specifications[0]->id());
    }

    #[TestDox('round-trips a synthesized default specification through load preserving source-qualified id, type, label, canonicalized resolves, and isDefault()')]
    public function testSynthesizedDefaultRoundTripsLoad(): void
    {
        $loader = new YamlBindingSpecificationLoader(
            [new ElementTypeSourceDirectory('core', self::FIXTURES_DIR . '/synthesized-default', 'Sw')],
            new ElementTypeNameResolver(),
            new DefaultBindingSpecificationSynthesizer(),
            new BindingSpecificationSerializer(),
            $this->canonicalizerForSynthesisScenarios(),
            $this->passingValidator(),
        );

        $specifications = $loader->load();

        static::assertCount(1, $specifications);
        $specification = $specifications[0];

        static::assertSame('Sw:Media:Image', $specification->id());
        static::assertSame('Sw:Media:Image', $specification->type());
        static::assertSame('Image', $specification->label());
        static::assertSame('core:Sw:Media:Image', $specification->qualifiedId());
        static::assertTrue($specification->isDefault());
        static::assertSame([], $specification->inputs());
        static::assertArrayHasKey('media', $specification->resolves());
        static::assertSame('entity', $specification->resolves()['media']->loader);
        static::assertSame(['entity' => 'media', 'property' => 'mediaId'], $specification->resolves()['media']->config);
    }

    #[DataProvider('throwsOnLoadFailureProvider')]
    #[TestDox('throws bindingSpecificationLoadFailed for $_dataName')]
    public function testThrowsOnLoadFailure(string $fixture, string $relativePath, string $reason): void
    {
        $directory = self::FIXTURES_DIR . '/' . $fixture;
        $fullPath = $directory . '/' . $relativePath;

        $loader = $this->createLoader([new ElementTypeSourceDirectory('core', $directory, 'Sw')]);

        $this->expectExceptionObject(
            ContentSystemException::bindingSpecificationLoadFailed($fullPath, $reason)
        );

        $loader->load();
    }

    #[TestDox('reports the duplicate id even when the duplicate entry would also fail shape validation')]
    public function testDuplicateIdIsReportedBeforeEntryShapeValidation(): void
    {
        // *.yaml files are collected before *.yml files (two findFiles passes), so image.yaml deterministically
        // registers "shared" first; banner.yml's duplicate must surface as the duplicate error, not as the
        // shape error its non-map entry would otherwise produce.
        $loader = $this->createLoader([new ElementTypeSourceDirectory('core', self::FIXTURES_DIR . '/duplicate-id-before-shape-validation', 'Sw')]);

        $this->expectExceptionObject(ContentSystemException::bindingSpecificationDuplicate('shared', 'image.yaml', 'banner.yml'));

        $loader->load();
    }

    #[TestDox('throws when the same source ships the same id across two directories')]
    public function testThrowsOnSameSourceAcrossDifferentDirectories(): void
    {
        $loader = $this->createLoader([
            new ElementTypeSourceDirectory('source-a', self::FIXTURES_DIR . '/same-source-across-directories/a', 'Sw'),
            new ElementTypeSourceDirectory('source-a', self::FIXTURES_DIR . '/same-source-across-directories/b', 'Sw'),
        ]);

        $this->expectExceptionObject(
            ContentSystemException::bindingSpecificationDuplicate('shared', 'source-a', 'source-a')
        );

        $loader->load();
    }

    #[DataProvider('rejectsInlineEntryWithForbiddenKeyProvider')]
    #[TestDox('rejects an inline entry that declares $_dataName')]
    public function testRejectsInlineEntryWithForbiddenKey(string $fixture, string $expectedMessage): void
    {
        $loader = $this->createLoader([new ElementTypeSourceDirectory('core', self::FIXTURES_DIR . '/' . $fixture, 'Sw')]);

        $this->expectExceptionObject(ContentSystemException::bindingSpecificationCanonicalizationFailed('image-binding', $expectedMessage));

        $loader->load();
    }

    #[TestDox('fails hard on unparsable YAML, surfacing the file path')]
    public function testFailsOnUnparsableYaml(): void
    {
        $directory = self::FIXTURES_DIR . '/unparsable-yaml';

        $loader = $this->createLoader([new ElementTypeSourceDirectory('core', $directory, 'Sw')]);

        $this->expectException(ContentSystemException::class);
        $this->expectExceptionMessageMatches('/Invalid YAML syntax/');
        $this->expectExceptionMessageMatches('/' . preg_quote($directory . '/media/broken.yaml', '/') . '/');

        $loader->load();
    }

    #[TestDox('throws a binding load failure, surfacing the violation path, when the validator reports a problem')]
    public function testFailsValidationForMalformedSpecification(): void
    {
        // The implicit type is registered (stub) and the entry carries no sugared resolves, so canonicalization
        // is a no-op.
        $directory = self::FIXTURES_DIR . '/malformed-specification';

        // Stub the validator to report one violation: this tests the loader's throw-on-violations wiring
        // (it surfaces the violation path via the load failure). The real constraint that would
        // produce such a violation is covered by the validator's own tests.
        $violations = new ConstraintViolationList([
            new ConstraintViolation('resolves entry "image" must declare a non-blank "loader"', null, [], null, 'bindings[broken].resolves[image].loader', null),
        ]);
        $failing = static::createStub(ValidatorInterface::class);
        $failing->method('validate')->willReturn($violations);
        $loader = $this->createLoader([new ElementTypeSourceDirectory('core', $directory, 'Sw')], $failing);

        $this->expectExceptionObject(ContentSystemException::bindingSpecificationLoadFailed($directory, ContentSystemException::violationMessages($violations)));

        $loader->load();
    }

    #[TestDox('rejects an authored bindings: id equal to the containing file\'s implicit type name as a reserved id')]
    public function testRejectsAuthoredIdEqualToImplicitTypeName(): void
    {
        // The type name is reserved unconditionally, independent of whether the file synthesizes a default:
        // this fixture declares no properties at all, so it synthesizes nothing, yet the reserved-id guard
        // still fires.
        $directory = self::FIXTURES_DIR . '/reserved-implicit-type-id';

        $loader = $this->createLoader([new ElementTypeSourceDirectory('core', $directory, 'Sw')]);

        $path = $directory . '/media/image.yaml';
        $this->expectExceptionObject(ContentSystemException::bindingSpecificationReservedId('Sw:Media:Image', 'Sw:Media:Image', $path));

        $loader->load();
    }

    #[TestDox('reports a duplicate when a resolvedBy file (.yaml) synthesizes the default id first and an authored entry (.yml) then collides with it')]
    public function testSynthesizedDefaultThenAuthoredCollisionReportsDuplicate(): void
    {
        // *.yaml files precede *.yml files in the loader's two-pass listing, so the resolvedBy file registers the
        // synthesized "Sw:Media:Image" default first; the authored entry in the .yml file then collides in the
        // bindings loop (the $seenIds[$id] duplicate check). The authored file's own implicit type is "Sw:Hero:Banner",
        // so the reserved-id check ($id === implicitType) passes and the duplicate check is what fires.
        $loader = new YamlBindingSpecificationLoader(
            [new ElementTypeSourceDirectory('core', self::FIXTURES_DIR . '/synthesized-default-then-authored-collision', 'Sw')],
            new ElementTypeNameResolver(),
            new DefaultBindingSpecificationSynthesizer(),
            new BindingSpecificationSerializer(),
            $this->canonicalizerForSynthesisScenarios(),
            $this->passingValidator(),
        );

        $this->expectExceptionObject(ContentSystemException::bindingSpecificationDuplicate('Sw:Media:Image', 'image.yaml', 'banner.yml'));

        $loader->load();
    }

    #[TestDox('reports a duplicate when an authored entry (.yaml) registers the id first and a resolvedBy file (.yml) then synthesizes the same default id')]
    public function testAuthoredIdThenSynthesizedDefaultCollisionReportsDuplicate(): void
    {
        // The authored file is *.yaml, so it registers "Sw:Media:Image" first (its own implicit type "Sw:Hero:Banner"
        // clears the reserved-id check); the resolvedBy file is *.yml, processed second, and its synthesized default
        // collides in the synthesized branch (the $seenIds[$implicitType] check) before that entry is canonicalized.
        $loader = new YamlBindingSpecificationLoader(
            [new ElementTypeSourceDirectory('core', self::FIXTURES_DIR . '/authored-id-then-synthesized-default-collision', 'Sw')],
            new ElementTypeNameResolver(),
            new DefaultBindingSpecificationSynthesizer(),
            new BindingSpecificationSerializer(),
            $this->canonicalizerForSynthesisScenarios(),
            $this->passingValidator(),
        );

        $this->expectExceptionObject(ContentSystemException::bindingSpecificationDuplicate('Sw:Media:Image', 'banner.yaml', 'image.yml'));

        $loader->load();
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function throwsOnLoadFailureProvider(): iterable
    {
        yield 'blank id' => ['blank-id', 'media/image.yaml', 'missing or empty "id"'];
        // A numeric YAML key decodes to a PHP int map key, so assertValidId sees a non-string id.
        yield 'non-string id' => ['non-string-id', 'media/image.yaml', 'missing or empty "id"'];
        // The fixture's id is 256 characters long, one over the maximum.
        yield 'id exceeds max length' => ['id-exceeds-max-length', 'media/image.yaml', 'id exceeds the maximum length of 255 characters'];
        yield 'scalar body' => ['scalar-body', 'media/scalar.yaml', 'YAML file must contain an array/map, got string'];
        yield 'bindings section is not a map' => ['bindings-not-a-map', 'media/image.yaml', 'the "bindings" section must be a map of specification id to entry, got string'];
        yield 'bindings entry is not a map' => ['bindings-entry-not-a-map', 'media/image.yaml', 'the "bindings" entry "image-binding" must be a map, got string'];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function rejectsInlineEntryWithForbiddenKeyProvider(): iterable
    {
        yield 'explicit type' => ['explicit-type', 'an inline binding entry must not declare "type"; the type is implicit from the containing element-type file.'];
        yield 'explicit id' => ['explicit-id', 'an inline binding entry must not declare "id"; the map key is the id.'];
    }

    /**
     * @param list<ElementTypeSourceDirectory> $directories
     */
    private function createLoader(array $directories, ?ValidatorInterface $validator = null): YamlBindingSpecificationLoader
    {
        // The loader validates the decoded DTO collection through its injected validator. These tests cover
        // loading MECHANICS (implicit type, dedup, file handling), not the constraints themselves, so a stub
        // validator is injected: it sidesteps the collection's dep-injected TypeConsistentBindingSpecification
        // (whose validator the default no-arg factory cannot build) and the fixtures' unregistered types. The real
        // structural and semantic validation is covered by their own dedicated tests.
        return new YamlBindingSpecificationLoader(
            $directories,
            new ElementTypeNameResolver(),
            new DefaultBindingSpecificationSynthesizer(),
            new BindingSpecificationSerializer(),
            $this->canonicalizer(),
            $validator ?? $this->passingValidator(),
        );
    }

    private function canonicalizer(): BindingSpecificationCanonicalizer
    {
        // The type registry accepts every type and the fixtures carry no sugared resolves, so the map resolver
        // and DAL registries are never reached during the load (canonicalization has its own dedicated test).
        $typeRegistry = static::createStub(AbstractContentSystemElementTypeRegistry::class);
        $typeRegistry->method('has')->willReturn(true);
        $typeRegistry->method('get')->willReturn(new ContentSystemElementTypeSpecification(
            'media-gallery',
            'Media gallery',
            '',
            null,
            null,
            new CopilotSpecification('', []),
            [],
            [],
        ));

        $mapResolver = static::createStub(AbstractContentSystemDataLoaderMapResolver::class);
        $mapResolver->method('resolve')->willReturn(new ContentSystemDataLoaderMap([], []));

        return new BindingSpecificationCanonicalizer(
            $typeRegistry,
            $mapResolver,
            static::createStub(DefinitionInstanceRegistry::class),
            static::createStub(SalesChannelDefinitionInstanceRegistry::class),
        );
    }

    /**
     * A real tier-A expansion for "Sw:Media:Image" (a declared MediaEntity reference, resolved to the "media"
     * entity name) plus an empty "Sw:Hero:Banner" for the reserved-id/cross-file-collision fixtures, which
     * author no resolves at all. Both names are needed because the two collision tests swap the .yaml/.yml roles:
     * the .yaml (always listed before the .yml) is the file that reaches full canonicalization, and it declares a
     * different type in each — the synthesized "Sw:Media:Image" in one, the authored file's own "Sw:Hero:Banner"
     * in the other. The colliding .yml throws at the duplicate check before it canonicalizes.
     */
    private function canonicalizerForSynthesisScenarios(): BindingSpecificationCanonicalizer
    {
        $types = [
            'Sw:Media:Image' => new ContentSystemElementTypeSpecification(
                'Sw:Media:Image',
                'Image',
                '',
                null,
                null,
                new CopilotSpecification('', []),
                ['media' => new PropertySpecification('media', new PropertyType(MediaEntity::class, false, null, null), false, '', '', null)],
                [],
            ),
            'Sw:Hero:Banner' => new ContentSystemElementTypeSpecification(
                'Sw:Hero:Banner',
                'Banner',
                '',
                null,
                null,
                new CopilotSpecification('', []),
                [],
                [],
            ),
        ];

        $typeRegistry = static::createStub(AbstractContentSystemElementTypeRegistry::class);
        $typeRegistry->method('has')->willReturnCallback(static fn (string $name): bool => isset($types[$name]));
        $typeRegistry->method('get')->willReturnCallback(static fn (string $name): ContentSystemElementTypeSpecification => $types[$name]);

        $mapResolver = static::createStub(AbstractContentSystemDataLoaderMapResolver::class);
        $mapResolver->method('resolve')->willReturn(new ContentSystemDataLoaderMap([], []));

        $mediaDefinition = static::createStub(EntityDefinition::class);
        $mediaDefinition->method('getEntityName')->willReturn('media');
        $mediaDefinition->method('getEntityClass')->willReturn(MediaEntity::class);

        $definitionRegistry = static::createStub(DefinitionInstanceRegistry::class);
        $definitionRegistry->method('getDefinitions')->willReturn(['media' => $mediaDefinition]);

        $salesChannelRegistry = static::createStub(SalesChannelDefinitionInstanceRegistry::class);
        $salesChannelRegistry->method('getSalesChannelDefinitions')->willReturn([]);

        return new BindingSpecificationCanonicalizer($typeRegistry, $mapResolver, $definitionRegistry, $salesChannelRegistry);
    }

    private function passingValidator(): ValidatorInterface
    {
        $validator = static::createStub(ValidatorInterface::class);
        $validator->method('validate')->willReturn(new ConstraintViolationList());

        return $validator;
    }
}
