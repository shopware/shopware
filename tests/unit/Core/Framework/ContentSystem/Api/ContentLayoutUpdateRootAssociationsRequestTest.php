<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\ContentLayoutUpdateRootAssociationsRequest;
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
#[CoversClass(ContentLayoutUpdateRootAssociationsRequest::class)]
class ContentLayoutUpdateRootAssociationsRequestTest extends TestCase
{
    /**
     * @return iterable<string, array{ContentLayoutUpdateRootAssociationsRequest}>
     */
    public static function edits(): iterable
    {
        yield 'request that only adds' => [new ContentLayoutUpdateRootAssociationsRequest(add: ['cover'])];
        yield 'request that only removes' => [new ContentLayoutUpdateRootAssociationsRequest(remove: ['cover'])];
    }

    #[DataProvider('edits')]
    public function testAcceptsAnEditWithOnePath(ContentLayoutUpdateRootAssociationsRequest $request): void
    {
        static::assertCount(0, $this->validator()->validate($request));
    }

    public function testRefusesAnEditWithoutAPathToAddOrRemove(): void
    {
        $violations = $this->validator()->validate(new ContentLayoutUpdateRootAssociationsRequest());

        static::assertCount(1, $violations);
        static::assertSame('add', $violations->get(0)->getPropertyPath());
    }

    /**
     * @return iterable<string, array{ContentLayoutUpdateRootAssociationsRequest, non-empty-string}>
     */
    public static function malformedPaths(): iterable
    {
        yield 'path to add' => [new ContentLayoutUpdateRootAssociationsRequest(add: ['cover..media']), 'add'];
        yield 'path to remove' => [new ContentLayoutUpdateRootAssociationsRequest(remove: ['cover..media']), 'remove'];
    }

    /**
     * @param non-empty-string $property
     */
    #[DataProvider('malformedPaths')]
    public function testRefusesAMalformedPath(ContentLayoutUpdateRootAssociationsRequest $request, string $property): void
    {
        $violations = $this->validator()->validate($request);

        static::assertCount(1, $violations);
        static::assertStringStartsWith($property, $violations->get(0)->getPropertyPath());
    }

    private function validator(): ValidatorInterface
    {
        return Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->setConstraintValidatorFactory(new ConstraintValidatorFactory([RootAssociationListValidator::class => new RootAssociationListValidator(new RootAssociationPathRule())]))
            ->getValidator();
    }
}
