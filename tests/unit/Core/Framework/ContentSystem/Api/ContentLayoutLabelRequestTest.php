<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\ContentLayoutLabelRequest;
use Shopware\Core\Framework\ContentSystem\Layout\Label\LayoutLabelManager;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContentLayoutLabelRequest::class)]
class ContentLayoutLabelRequestTest extends TestCase
{
    #[TestDox('accepts each colour of the palette')]
    public function testAcceptsEachColorOfThePalette(): void
    {
        foreach (LayoutLabelManager::COLORS as $color) {
            static::assertSame([], $this->validate(new ContentLayoutLabelRequest('Legal', $color)), $color);
        }
    }

    #[TestDox('accepts a name of 255 characters between spaces')]
    public function testAcceptsANameOfTheMaximumLength(): void
    {
        static::assertSame([], $this->validate(new ContentLayoutLabelRequest(' ' . str_repeat('a', 255) . ' ', 'teal')));
    }

    #[DataProvider('invalidRequestProvider')]
    #[TestDox('rejects $_dataName')]
    public function testRejectsAnInvalidRequest(ContentLayoutLabelRequest $request, string $propertyPath): void
    {
        static::assertSame([$propertyPath], $this->validate($request));
    }

    /**
     * @return iterable<string, array{ContentLayoutLabelRequest, string}>
     */
    public static function invalidRequestProvider(): iterable
    {
        yield 'an empty name' => [new ContentLayoutLabelRequest('', 'teal'), 'name'];
        yield 'a name of only spaces' => [new ContentLayoutLabelRequest('   ', 'teal'), 'name'];
        yield 'a name longer than 255 characters' => [new ContentLayoutLabelRequest(str_repeat('a', 256), 'teal'), 'name'];
        yield 'a colour that is not in the palette' => [new ContentLayoutLabelRequest('Legal', 'blue'), 'color'];
        yield 'a colour value instead of a colour of the palette' => [new ContentLayoutLabelRequest('Legal', '#ff0000'), 'color'];
        yield 'an empty colour' => [new ContentLayoutLabelRequest('Legal', ''), 'color'];
    }

    /**
     * @return list<string> the property path of each violation
     */
    private function validate(ContentLayoutLabelRequest $request): array
    {
        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($request);

        return array_map(static fn (int $index): string => $violations->get($index)->getPropertyPath(), array_keys(iterator_to_array($violations)));
    }
}
