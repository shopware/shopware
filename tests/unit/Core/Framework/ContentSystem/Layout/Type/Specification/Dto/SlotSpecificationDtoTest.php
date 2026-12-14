<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\Type\Specification\Dto;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\SlotRepeatSpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\Dto\SlotSpecificationDto;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotContentNode;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotRepeatSpecification;
use Shopware\Core\Framework\ContentSystem\Layout\Type\Specification\SlotSpecification;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SlotSpecificationDto::class)]
class SlotSpecificationDtoTest extends TestCase
{
    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        $this->validator = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->getValidator();
    }

    public function testSpecificationKeepsTheTitleAndSnippets(): void
    {
        $dto = new SlotSpecificationDto(
            'media',
            1,
            [],
            'Product media.',
            title: 'Media',
            titleSnippet: 'plugin.card.slots.media.title',
            descriptionSnippet: 'plugin.card.slots.media.description',
        );

        $schema = $dto->toSlotSpecification()->toSchema();

        static::assertArrayHasKey('title', $schema);
        static::assertArrayHasKey('titleSnippet', $schema);
        static::assertArrayHasKey('descriptionSnippet', $schema);
        static::assertSame('Media', $schema['title']);
        static::assertSame('plugin.card.slots.media.title', $schema['titleSnippet']);
        static::assertSame('plugin.card.slots.media.description', $schema['descriptionSnippet']);
    }

    public function testAcceptsASlotWithoutTitleAndSnippets(): void
    {
        $dto = new SlotSpecificationDto('media', null, [], '');

        static::assertCount(0, $this->validator->validate($dto));
        static::assertArrayNotHasKey('title', $dto->toSlotSpecification()->toSchema());
    }

    #[DataProvider('blankOptionalTextProvider')]
    public function testRejectsBlankOptionalText(string $field, SlotSpecificationDto $dto): void
    {
        $violatedPaths = [];
        foreach ($this->validator->validate($dto) as $violation) {
            $violatedPaths[] = $violation->getPropertyPath();
        }

        static::assertSame([$field], $violatedPaths);
    }

    /**
     * @return iterable<string, array{string, SlotSpecificationDto}>
     */
    public static function blankOptionalTextProvider(): iterable
    {
        yield 'a declared title must not be blank' => ['title', new SlotSpecificationDto('media', null, [], '', title: '')];
        yield 'a declared title snippet must not be blank' => ['titleSnippet', new SlotSpecificationDto('media', null, [], '', titleSnippet: '')];
        yield 'a declared description snippet must not be blank' => ['descriptionSnippet', new SlotSpecificationDto('media', null, [], '', descriptionSnippet: '')];
    }

    public function testBuildsASlotRenderedOnceWithoutRepeat(): void
    {
        $slot = (new SlotSpecificationDto('media', 1, ['Sw:Media:Image'], 'Media slot.'))->toSlotSpecification();

        static::assertEquals(new SlotSpecification('media', 1, ['Sw:Media:Image'], 'Media slot.'), $slot);
    }

    public function testCarriesTheRepeatIntoTheSlot(): void
    {
        $dto = new SlotSpecificationDto('product-card', null, [], 'Per product.', new SlotRepeatSpecificationDto(over: 'listing', as: 'product'));

        static::assertEquals(new SlotRepeatSpecification('listing', 'product'), $dto->toSlotSpecification()->repeat());
    }

    public function testBuildsTheDefaultContentAsANodeTree(): void
    {
        $dto = new SlotSpecificationDto('product-card', null, [], 'Per product.', defaultContent: [
            [
                'component' => 'Sw:Product:Card',
                'properties' => ['layout' => 'listing'],
                'slots' => ['footer-bottom' => [['component' => 'Sw:Content:Text', 'properties' => ['text' => 'Badge']]]],
            ],
            ['component' => 'Sw:Content:Text'],
        ]);

        static::assertEquals([
            new SlotContentNode(
                'Sw:Product:Card',
                properties: ['layout' => 'listing'],
                slots: ['footer-bottom' => [new SlotContentNode('Sw:Content:Text', properties: ['text' => 'Badge'])]],
            ),
            new SlotContentNode('Sw:Content:Text'),
        ], $dto->toSlotSpecification()->defaultContent());
    }
}
