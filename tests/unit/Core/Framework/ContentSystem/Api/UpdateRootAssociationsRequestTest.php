<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\ContentLayoutUpdateRootAssociationsRequest;
use Shopware\Core\Framework\ContentSystem\Api\UpdateRootAssociationsRequest;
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
#[CoversClass(UpdateRootAssociationsRequest::class)]
#[CoversClass(ContentLayoutUpdateRootAssociationsRequest::class)]
class UpdateRootAssociationsRequestTest extends TestCase
{
    /**
     * @return iterable<string, array{object}>
     */
    public static function edits(): iterable
    {
        yield 'draft request that only adds' => [new UpdateRootAssociationsRequest([], add: ['cover'])];
        yield 'draft request that only removes' => [new UpdateRootAssociationsRequest(['cover'], remove: ['cover'])];
        yield 'persisted request that only adds' => [new ContentLayoutUpdateRootAssociationsRequest(add: ['cover'])];
        yield 'persisted request that only removes' => [new ContentLayoutUpdateRootAssociationsRequest(remove: ['cover'])];
    }

    #[DataProvider('edits')]
    public function testAcceptsAnEditWithOnePath(object $request): void
    {
        static::assertCount(0, $this->validator()->validate($request));
    }

    /**
     * @return iterable<string, array{object}>
     */
    public static function emptyEdits(): iterable
    {
        yield 'draft request' => [new UpdateRootAssociationsRequest(['cover'])];
        yield 'persisted request' => [new ContentLayoutUpdateRootAssociationsRequest()];
    }

    #[DataProvider('emptyEdits')]
    public function testRefusesAnEditWithoutAPathToAddOrRemove(object $request): void
    {
        $violations = $this->validator()->validate($request);

        static::assertCount(1, $violations);
        static::assertSame('add', $violations->get(0)->getPropertyPath());
    }

    public function testRefusesAMalformedPathToAdd(): void
    {
        $violations = $this->validator()->validate(new ContentLayoutUpdateRootAssociationsRequest(add: ['cover..media']));

        static::assertCount(1, $violations);
        static::assertStringStartsWith('add', $violations->get(0)->getPropertyPath());
    }

    private function validator(): ValidatorInterface
    {
        return Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->setConstraintValidatorFactory(new ConstraintValidatorFactory([RootAssociationListValidator::class => new RootAssociationListValidator(new RootAssociationPathRule())]))
            ->getValidator();
    }
}
