<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\ContentLayoutWriteRequest;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationListValidator;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationPathRule;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContentLayoutWriteRequest::class)]
class ContentLayoutWriteRequestTest extends TestCase
{
    #[TestDox('accepts a row without a live revision, which creates the layout from its fields')]
    public function testAcceptsACreatingRow(): void
    {
        $violations = $this->validate([
            ['id' => Uuid::randomHex(), 'expectedHeadRevisionId' => null, 'layout' => [], 'rootAssociations' => [], 'fields' => ['name' => 'Home', 'version' => '1', 'rootSource' => 'product']],
        ]);

        static::assertCount(0, $violations);
    }

    #[TestDox('accepts a row that replaces a live revision without touching the layout fields')]
    public function testAcceptsAReplacingRowWithoutFields(): void
    {
        $violations = $this->validate([
            ['id' => Uuid::randomHex(), 'expectedHeadRevisionId' => Uuid::randomHex(), 'layout' => [], 'rootAssociations' => []],
        ]);

        static::assertCount(0, $violations);
    }

    #[TestDox('accepts a row whose root associations are one-segment and nested paths')]
    public function testAcceptsARowWithRootAssociations(): void
    {
        $violations = $this->validate([
            ['id' => Uuid::randomHex(), 'expectedHeadRevisionId' => Uuid::randomHex(), 'layout' => [], 'rootAssociations' => ['media', 'manufacturer.media']],
        ]);

        static::assertCount(0, $violations);
    }

    #[TestDox('rejects a body without rows')]
    public function testRejectsABodyWithoutRows(): void
    {
        $violations = $this->validate([]);

        static::assertCount(1, $violations);
        static::assertSame('rows', $violations->get(0)->getPropertyPath());
    }

    #[TestDox('rejects a layout named in a second row, which would read the state the first row wrote')]
    public function testRejectsALayoutNamedTwice(): void
    {
        $id = Uuid::randomHex();

        $violations = $this->validate([
            ['id' => $id, 'expectedHeadRevisionId' => null, 'layout' => [], 'rootAssociations' => []],
            ['id' => Uuid::randomHex(), 'expectedHeadRevisionId' => null, 'layout' => [], 'rootAssociations' => []],
            ['id' => $id, 'expectedHeadRevisionId' => Uuid::randomHex(), 'layout' => [], 'rootAssociations' => []],
        ]);

        static::assertCount(1, $violations);
        static::assertSame('rows[2].id', $violations->get(0)->getPropertyPath());
    }

    /**
     * @param array<string, mixed> $row
     */
    #[DataProvider('invalidRowProvider')]
    #[TestDox('rejects $_dataName')]
    public function testRejectsAnInvalidRow(array $row, string $propertyPath): void
    {
        $violations = $this->validate([$row]);

        static::assertCount(1, $violations);
        static::assertSame($propertyPath, $violations->get(0)->getPropertyPath());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function invalidRowProvider(): iterable
    {
        $id = Uuid::randomHex();

        yield 'a row that does not say which live revision it replaces' => [
            ['id' => $id, 'layout' => [], 'rootAssociations' => []],
            'rows[0][expectedHeadRevisionId]',
        ];
        yield 'a row whose id is no UUID' => [
            ['id' => 'not-a-uuid', 'expectedHeadRevisionId' => null, 'layout' => [], 'rootAssociations' => []],
            'rows[0][id]',
        ];
        yield 'a row whose expected live revision is no UUID' => [
            ['id' => $id, 'expectedHeadRevisionId' => 'not-a-uuid', 'layout' => [], 'rootAssociations' => []],
            'rows[0][expectedHeadRevisionId]',
        ];
        yield 'a row without a layout tree' => [
            ['id' => $id, 'expectedHeadRevisionId' => null, 'layout' => null, 'rootAssociations' => []],
            'rows[0][layout]',
        ];
        yield 'a row with a field outside the write contract' => [
            ['id' => $id, 'expectedHeadRevisionId' => null, 'layout' => [], 'rootAssociations' => [], 'versionId' => $id],
            'rows[0][versionId]',
        ];
        yield 'a row without root associations' => [
            ['id' => $id, 'expectedHeadRevisionId' => null, 'layout' => []],
            'rows[0][rootAssociations]',
        ];
        yield 'a row whose root associations are null' => [
            ['id' => $id, 'expectedHeadRevisionId' => null, 'layout' => [], 'rootAssociations' => null],
            'rows[0][rootAssociations]',
        ];
        yield 'a row whose root associations are keyed by name instead of a list' => [
            ['id' => $id, 'expectedHeadRevisionId' => null, 'layout' => [], 'rootAssociations' => ['media' => 'media']],
            'rows[0][rootAssociations]',
        ];
        yield 'a row whose root association path has an empty segment' => [
            ['id' => $id, 'expectedHeadRevisionId' => null, 'layout' => [], 'rootAssociations' => ['media', 'manufacturer..media']],
            'rows[0][rootAssociations][1]',
        ];
        yield 'a row whose root association is no string' => [
            ['id' => $id, 'expectedHeadRevisionId' => null, 'layout' => [], 'rootAssociations' => [1]],
            'rows[0][rootAssociations][0]',
        ];
        yield 'an association among the layout fields, which would reach past the row lock' => [
            ['id' => $id, 'expectedHeadRevisionId' => null, 'layout' => [], 'rootAssociations' => [], 'fields' => ['drafts' => []]],
            'rows[0][fields][drafts]',
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function validate(array $rows): ConstraintViolationListInterface
    {
        /** @phpstan-ignore argument.type (invalid rows are the input under test) */
        $request = new ContentLayoutWriteRequest($rows);

        return Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->setConstraintValidatorFactory(new ConstraintValidatorFactory([RootAssociationListValidator::class => new RootAssociationListValidator(new RootAssociationPathRule())]))
            ->getValidator()
            ->validate($request);
    }
}
