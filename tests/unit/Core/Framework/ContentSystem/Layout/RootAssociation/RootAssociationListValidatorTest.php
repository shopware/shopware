<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\RootAssociation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationList;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationListValidator;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationPathRule;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(RootAssociationListValidator::class)]
class RootAssociationListValidatorTest extends TestCase
{
    #[TestDox('passes a list of valid paths and an empty list')]
    public function testPassesAValidList(): void
    {
        static::assertCount(0, $this->validate(['manufacturer', 'manufacturer.media']));
        static::assertCount(0, $this->validate([]));
    }

    #[TestDox('passes null, leaving a required list to NotNull')]
    public function testPassesNull(): void
    {
        static::assertCount(0, $this->validate(null));
    }

    #[DataProvider('notAListProvider')]
    #[TestDox('reports $_dataName once, at the list')]
    public function testReportsAValueThatIsNotAListAtTheList(mixed $value): void
    {
        $violations = $this->validate($value);

        static::assertCount(1, $violations);
        static::assertSame('', $violations->get(0)->getPropertyPath());
        static::assertSame(RootAssociationList::INVALID_ERROR, $violations->get(0)->getCode());
        static::assertSame('The root associations must be a list of association paths.', $violations->get(0)->getMessage());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function notAListProvider(): iterable
    {
        yield 'a string' => ['manufacturer'];
        yield 'a string-keyed map' => [['a' => 'manufacturer']];
    }

    #[TestDox('reports each malformed or non-string entry at its index and passes the valid ones')]
    public function testReportsEachInvalidEntryAtItsIndex(): void
    {
        $violations = $this->validate(['manufacturer', 'media.', 7]);

        static::assertCount(2, $violations);
        static::assertSame('[1]', $violations->get(0)->getPropertyPath());
        static::assertSame('media.', $violations->get(0)->getInvalidValue());
        static::assertSame(RootAssociationList::INVALID_ERROR, $violations->get(0)->getCode());
        static::assertSame('[2]', $violations->get(1)->getPropertyPath());
        static::assertSame(7, $violations->get(1)->getInvalidValue());
    }

    #[TestDox('refuses a constraint it does not validate')]
    public function testRefusesAForeignConstraint(): void
    {
        $this->expectException(UnexpectedTypeException::class);

        (new RootAssociationListValidator(new RootAssociationPathRule()))->validate([], new NotNull());
    }

    private function validate(mixed $value): ConstraintViolationListInterface
    {
        return Validation::createValidatorBuilder()
            ->setConstraintValidatorFactory(new ConstraintValidatorFactory([RootAssociationListValidator::class => new RootAssociationListValidator(new RootAssociationPathRule())]))
            ->getValidator()
            ->validate($value, new RootAssociationList());
    }
}
