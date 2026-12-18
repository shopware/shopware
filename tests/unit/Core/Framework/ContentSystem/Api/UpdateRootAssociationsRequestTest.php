<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\UpdateRootAssociationsRequest;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationListValidator;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationPathRule;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Serializer\Exception\MissingConstructorArgumentsException;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(UpdateRootAssociationsRequest::class)]
class UpdateRootAssociationsRequestTest extends TestCase
{
    public function testRequiresTheRootAssociationList(): void
    {
        try {
            (new Serializer([new ObjectNormalizer()]))->denormalize([], UpdateRootAssociationsRequest::class);
            static::fail(UpdateRootAssociationsRequest::class . ' was built without a rootAssociations list');
        } catch (MissingConstructorArgumentsException $exception) {
            static::assertContains('rootAssociations', $exception->getMissingConstructorArguments());
        }
    }

    /**
     * @return iterable<string, array{UpdateRootAssociationsRequest}>
     */
    public static function edits(): iterable
    {
        yield 'request that only adds' => [new UpdateRootAssociationsRequest([], add: ['cover'])];
        yield 'request that only removes' => [new UpdateRootAssociationsRequest(['cover'], remove: ['cover'])];
    }

    #[DataProvider('edits')]
    public function testAcceptsAnEditWithOnePath(UpdateRootAssociationsRequest $request): void
    {
        static::assertCount(0, $this->validator()->validate($request));
    }

    public function testRefusesAnEditWithoutAPathToAddOrRemove(): void
    {
        $violations = $this->validator()->validate(new UpdateRootAssociationsRequest(['cover']));

        static::assertCount(1, $violations);
        static::assertSame('add', $violations->get(0)->getPropertyPath());
    }

    /**
     * @return iterable<string, array{UpdateRootAssociationsRequest, non-empty-string}>
     */
    public static function malformedPaths(): iterable
    {
        yield 'path to add' => [new UpdateRootAssociationsRequest([], add: ['cover..media']), 'add'];
        yield 'path to remove' => [new UpdateRootAssociationsRequest([], remove: ['cover..media']), 'remove'];
    }

    /**
     * @param non-empty-string $property
     */
    #[DataProvider('malformedPaths')]
    public function testRefusesAMalformedPath(UpdateRootAssociationsRequest $request, string $property): void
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
