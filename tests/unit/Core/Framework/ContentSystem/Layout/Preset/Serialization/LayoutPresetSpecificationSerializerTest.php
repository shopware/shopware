<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Preset\Serialization;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Preset\Serialization\LayoutPresetSpecificationSerializer;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationList;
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
#[CoversClass(LayoutPresetSpecificationSerializer::class)]
class LayoutPresetSpecificationSerializerTest extends TestCase
{
    public function testSnippetReferencesSurviveAppPersistence(): void
    {
        $serializer = $this->serializer();
        $dto = $serializer->denormalize([
            'name' => 'Text', 'nameSnippet' => 'plugin.preset.name',
            'description' => 'A text preset.', 'descriptionSnippet' => 'plugin.preset.description',
            'icon' => 'regular-star', 'layout' => [],
        ]);
        $persisted = json_encode($serializer->normalize($dto), \JSON_THROW_ON_ERROR);
        $restored = $serializer->denormalize(json_decode($persisted, true, 512, \JSON_THROW_ON_ERROR));

        static::assertSame('Text', $restored->name);
        static::assertSame('plugin.preset.name', $restored->nameSnippet);
        static::assertSame('plugin.preset.description', $restored->descriptionSnippet);
    }

    #[DataProvider('illustrationProvider')]
    public function testRoundTripsTheIndependentIllustrationThroughAppJson(?string $illustration): void
    {
        $serializer = $this->serializer();
        $dto = $serializer->denormalize(['name' => 'Text', 'description' => 'Text preset.', 'icon' => 'regular-star', 'layout' => [], 'illustration' => $illustration]);
        $persisted = json_encode($serializer->normalize($dto), \JSON_THROW_ON_ERROR);
        $restored = $serializer->denormalize(json_decode($persisted, true, 512, \JSON_THROW_ON_ERROR));

        static::assertSame('regular-star', $restored->icon);
        static::assertSame($illustration, $restored->illustration);
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function illustrationProvider(): iterable
    {
        yield 'separate SVG key' => ['media-image'];
        yield 'new illustration without an Administration registration' => ['custom-illustration'];
        yield 'Meteor icon only' => [null];
    }

    public function testRejectsBlankIllustration(): void
    {
        $illustration = '';
        $dto = $this->serializer()->denormalize(['name' => 'Text', 'description' => 'Text preset.', 'icon' => 'regular-star', 'layout' => [], 'rootAssociations' => [], 'illustration' => $illustration]);
        $violations = $this->validator()->validate($dto);

        static::assertCount(1, $violations);
        static::assertSame('illustration', $violations->get(0)->getPropertyPath());
    }

    #[TestDox('rejects a declaration that omits its root associations')]
    public function testRejectsAnOmittedRootAssociationList(): void
    {
        $dto = $this->serializer()->denormalize(['name' => 'Text', 'description' => 'Text preset.', 'icon' => 'regular-star', 'layout' => []]);
        $violations = $this->validator()->validate($dto);

        static::assertCount(1, $violations);
        static::assertSame('rootAssociations', $violations->get(0)->getPropertyPath());
        static::assertSame('The "rootAssociations" field must be declared.', $violations->get(0)->getMessage());
    }

    #[TestDox('reports a declared root association value that is not a list as a list violation, not as an omission')]
    public function testRejectsARootAssociationValueThatIsNotAList(): void
    {
        $dto = $this->serializer()->denormalize(['name' => 'Text', 'description' => 'Text preset.', 'icon' => 'regular-star', 'layout' => [], 'rootAssociations' => 'manufacturer.media']);
        $violations = $this->validator()->validate($dto);

        static::assertCount(1, $violations);
        static::assertSame('rootAssociations', $violations->get(0)->getPropertyPath());
        static::assertSame(RootAssociationList::INVALID_ERROR, $violations->get(0)->getCode());
        static::assertSame('The root associations must be a list of association paths.', $violations->get(0)->getMessage());
    }

    #[TestDox('rejects a declared root association that is not of path shape, pointing at its index')]
    public function testRejectsAMalformedRootAssociation(): void
    {
        $dto = $this->serializer()->denormalize(['name' => 'Text', 'description' => 'Text preset.', 'icon' => 'regular-star', 'layout' => [], 'rootAssociations' => ['manufacturer', 'media.']]);
        $violations = $this->validator()->validate($dto);

        static::assertCount(1, $violations);
        static::assertSame('rootAssociations[1]', $violations->get(0)->getPropertyPath());
        static::assertSame(RootAssociationList::INVALID_ERROR, $violations->get(0)->getCode());
    }

    #[TestDox('keeps an empty root association list through the JSON an app preset is stored as, and validates it')]
    public function testEmptyRootAssociationListSurvivesAppJson(): void
    {
        $serializer = $this->serializer();
        $dto = $serializer->denormalize(['name' => 'Text', 'description' => 'Text preset.', 'icon' => 'regular-star', 'layout' => [], 'rootAssociations' => []]);

        $stored = json_decode(json_encode($serializer->normalize($dto), \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);
        $restored = $serializer->denormalize($stored);

        static::assertSame([], $restored->rootAssociations);
        static::assertCount(0, $this->validator()->validate($restored));
    }

    #[TestDox('denormalizes the raw authoring form into a dto without compiling')]
    public function testDenormalizeMapsRawToDto(): void
    {
        $dto = $this->serializer()->denormalize([
            'name' => 'Text block',
            'description' => 'A text block.',
            'icon' => 'regular-align-left',
            'layout' => [['component' => 'Sw:Content:Text']],
        ]);

        static::assertSame('Text block', $dto->name);
        static::assertSame('A text block.', $dto->description);
        static::assertSame('regular-align-left', $dto->icon);
        static::assertSame([['component' => 'Sw:Content:Text']], $dto->layout);
        static::assertNull($dto->rootAssociations);
    }

    #[TestDox('coerces absent or non-string metadata to empty strings so validation rejects it')]
    public function testDenormalizeCoercesMissingMetadataToEmpty(): void
    {
        $dto = $this->serializer()->denormalize(['name' => 'Empty', 'layout' => []]);

        static::assertSame('', $dto->description);
        static::assertSame('', $dto->icon);
        static::assertNull($dto->category);
        static::assertNull($dto->illustration);
        static::assertSame(0, $dto->priority);
    }

    #[TestDox('normalizes a dto back into the raw authoring form')]
    public function testNormalizeIsInverseOfDenormalize(): void
    {
        $serializer = $this->serializer();

        $raw = [
            'name' => 'Text block',
            'description' => 'A text block.',
            'icon' => 'regular-align-left',
            'layout' => [['component' => 'Sw:Content:Text']],
            'rootAssociations' => ['manufacturer.media'],
        ];

        static::assertSame($raw, $serializer->normalize($serializer->denormalize($raw)));
    }

    #[DataProvider('metadataProvider')]
    public function testRoundTripsCategoryAndPriorityThroughAppJson(?string $category, int $priority): void
    {
        $serializer = $this->serializer();
        $dto = $serializer->denormalize([
            'name' => 'Text block',
            'description' => 'A text block.',
            'icon' => 'regular-align-left',
            'layout' => [],
            'category' => $category,
            'priority' => $priority,
        ]);
        $persisted = json_encode($serializer->normalize($dto), \JSON_THROW_ON_ERROR);
        $restored = $serializer->denormalize(json_decode($persisted, true, 512, \JSON_THROW_ON_ERROR));

        static::assertSame($category, $restored->category);
        static::assertSame($priority, $restored->priority);
    }

    /**
     * @return iterable<string, array{string|null, int}>
     */
    public static function metadataProvider(): iterable
    {
        yield 'content preset' => ['content', 200];
        yield 'lower priority in a custom category' => ['my-plugin', -100];
        yield 'default metadata' => [null, 0];
    }

    #[DataProvider('invalidMetadataProvider')]
    public function testRejectsMalformedMetadata(string $field, mixed $value): void
    {
        $this->expectException(\TypeError::class);

        $dto = $this->serializer()->denormalize([$field => $value]);

        static::fail('Unexpectedly accepted invalid ' . $field . ' in preset ' . $dto->name . '.');
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function invalidMetadataProvider(): iterable
    {
        yield 'numeric priority string' => ['priority', '100'];
        yield 'whole number priority float' => ['priority', 100.0];
        yield 'fractional priority' => ['priority', 1.5];
        yield 'boolean priority' => ['priority', true];
        yield 'explicit null priority' => ['priority', null];
        yield 'priority array' => ['priority', []];
        yield 'numeric category' => ['category', 100];
        yield 'boolean category' => ['category', false];
        yield 'category array' => ['category', []];
        yield 'numeric illustration' => ['illustration', 100];
        yield 'boolean illustration' => ['illustration', true];
        yield 'illustration array' => ['illustration', []];
    }

    private function validator(): ValidatorInterface
    {
        return Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->setConstraintValidatorFactory(new ConstraintValidatorFactory([RootAssociationListValidator::class => new RootAssociationListValidator(new RootAssociationPathRule())]))
            ->getValidator();
    }

    private function serializer(): LayoutPresetSpecificationSerializer
    {
        return new LayoutPresetSpecificationSerializer();
    }
}
