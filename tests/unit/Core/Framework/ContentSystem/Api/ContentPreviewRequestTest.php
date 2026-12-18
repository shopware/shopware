<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\ContentPreviewRequest;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationListValidator;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationPathRule;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\ConstraintValidatorFactory;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The DTO's own constraint attributes, evaluated the way both sides evaluate them: `#[MapRequestPayload]` at
 * the HTTP boundary and `ContentPreviewPayloadStore::assertDeclaredConstraints()` on redemption both validate
 * the object against its class metadata, which is what an attribute-mapped validator builds here.
 *
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContentPreviewRequest::class)]
class ContentPreviewRequestTest extends TestCase
{
    #[TestDox('accepts an empty element tree for a blank preview page')]
    public function testAcceptsAnEmptyLayout(): void
    {
        static::assertCount(0, $this->validator()->validate($this->request([], [])));
    }

    /**
     * Only the shape is judged: whether a path resolves against the entity is not, so a well-formed path naming
     * no association passes.
     */
    #[TestDox('accepts well-formed root associations, including a path that names no association')]
    public function testAcceptsWellFormedRootAssociations(): void
    {
        static::assertCount(0, $this->validator()->validate($this->request([], rootAssociations: ['manufacturer.media', 'noSuchAssociation'])));
    }

    /**
     * @param list<string> $rootAssociations
     */
    #[DataProvider('rejectedRootAssociationsProvider')]
    #[TestDox('rejects root associations that are $_dataName')]
    public function testRejectsMalformedRootAssociations(array $rootAssociations, string $expectedPath): void
    {
        $violations = $this->validator()->validate($this->request([], rootAssociations: $rootAssociations));

        static::assertCount(1, $violations);
        static::assertSame($expectedPath, $violations->get(0)->getPropertyPath());
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function rejectedRootAssociationsProvider(): iterable
    {
        yield 'holding an empty path' => [['manufacturer.media', ''], 'rootAssociations[1]'];
        yield 'holding a path with an empty segment' => [['manufacturer..media'], 'rootAssociations[0]'];
        yield 'holding a path with a trailing dot' => [['manufacturer.'], 'rootAssociations[0]'];
    }

    /**
     * PHP casts a JSON member name to an integer array key only in canonical decimal form, so this stays a
     * string key and the constraint's `is_string($key)` branch never fires — the same branch an ordinary
     * name takes, which is why this is one representative case rather than one per PHP-casting boundary.
     */
    #[TestDox('accepts a query parameter name PHP would not cast to an integer key')]
    public function testAcceptsAQueryParameterNameThatStaysAString(): void
    {
        static::assertCount(0, $this->validator()->validate($this->request(['elementId' => 'el-1'])));
    }

    /**
     * @param array<array-key, mixed> $queryParameters
     */
    #[DataProvider('rejectedQueryParameterKeyProvider')]
    #[TestDox('rejects $_dataName as a query parameter name')]
    public function testRejectsAQueryParameterNameThatIsNotAString(array $queryParameters, string $expectedMessage): void
    {
        $violations = $this->validator()->validate($this->request($queryParameters));

        static::assertCount(1, $violations);
        static::assertSame('queryParameters', $violations->get(0)->getPropertyPath());
        static::assertSame($expectedMessage, (string) $violations->get(0)->getMessage());
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>, string}>
     */
    public static function rejectedQueryParameterKeyProvider(): iterable
    {
        yield 'the JSON member name "0"' => [
            json_decode('{"0":"x"}', true, 512, \JSON_THROW_ON_ERROR),
            'Query parameter name "0" must be a string.',
        ];

        yield 'the JSON member name "12"' => [
            json_decode('{"12":"x"}', true, 512, \JSON_THROW_ON_ERROR),
            'Query parameter name "12" must be a string.',
        ];

        yield 'the JSON member name "-3"' => [
            json_decode('{"-3":"x"}', true, 512, \JSON_THROW_ON_ERROR),
            'Query parameter name "-3" must be a string.',
        ];
    }

    /**
     * @param array<array-key, mixed> $queryParameters
     * @param array<int|string, mixed> $layout
     * @param list<string> $rootAssociations
     */
    private function request(array $queryParameters, array $layout = [['id' => 'el-1', 'component' => 'Sw:Block']], array $rootAssociations = []): ContentPreviewRequest
    {
        return new ContentPreviewRequest(
            layout: $layout,
            rootAssociations: $rootAssociations,
            entityType: 'product',
            entityId: 'prod-1',
            salesChannelId: 'sales-channel-1',
            queryParameters: $queryParameters,
        );
    }

    private function validator(): ValidatorInterface
    {
        return Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->setConstraintValidatorFactory(new ConstraintValidatorFactory([
                RootAssociationListValidator::class => new RootAssociationListValidator(new RootAssociationPathRule()),
            ]))
            ->getValidator();
    }
}
