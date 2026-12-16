<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\ContentLayoutOverviewViewUpdateRequest;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContentLayoutOverviewViewUpdateRequest::class)]
class ContentLayoutOverviewViewUpdateRequestTest extends TestCase
{
    private const STATE = [
        'baseView' => 'all',
        'filter' => ['kinds' => ['landing_page'], 'statuses' => [], 'recent' => false, 'unused' => true],
        'sort' => null,
        'columns' => null,
    ];

    #[DataProvider('validRequestProvider')]
    #[TestDox('accepts $_dataName')]
    public function testAcceptsAValidRequest(ContentLayoutOverviewViewUpdateRequest $request): void
    {
        static::assertSame([], $this->validate($request));
    }

    /**
     * @return iterable<string, array{ContentLayoutOverviewViewUpdateRequest}>
     */
    public static function validRequestProvider(): iterable
    {
        yield 'an update that changes nothing' => [new ContentLayoutOverviewViewUpdateRequest()];
        yield 'only a new name' => [new ContentLayoutOverviewViewUpdateRequest(name: 'Autumn campaign')];
        yield 'a name of 255 characters' => [new ContentLayoutOverviewViewUpdateRequest(name: str_repeat('a', 255))];
        yield 'only the choice to share the view' => [new ContentLayoutOverviewViewUpdateRequest(shared: true)];
        yield 'only a new state' => [new ContentLayoutOverviewViewUpdateRequest(state: self::STATE)];
    }

    #[DataProvider('invalidRequestProvider')]
    #[TestDox('rejects $_dataName')]
    public function testRejectsAnInvalidRequest(ContentLayoutOverviewViewUpdateRequest $request, string $propertyPath): void
    {
        static::assertSame([$propertyPath], $this->validate($request));
    }

    /**
     * @return iterable<string, array{ContentLayoutOverviewViewUpdateRequest, string}>
     */
    public static function invalidRequestProvider(): iterable
    {
        yield 'an empty name' => [new ContentLayoutOverviewViewUpdateRequest(name: ''), 'name'];
        yield 'a name of only spaces' => [new ContentLayoutOverviewViewUpdateRequest(name: '   '), 'name'];
        yield 'a name longer than 255 characters' => [new ContentLayoutOverviewViewUpdateRequest(name: str_repeat('a', 256)), 'name'];
        yield 'a name of 255 characters between spaces, which are stored with it' => [new ContentLayoutOverviewViewUpdateRequest(name: ' ' . str_repeat('a', 255) . ' '), 'name'];
        yield 'a state without filters' => [new ContentLayoutOverviewViewUpdateRequest(state: array_diff_key(self::STATE, ['filter' => true])), 'state[filter]'];
        yield 'a state of more than 16384 bytes' => [new ContentLayoutOverviewViewUpdateRequest(state: [...self::STATE, 'filter' => [...self::STATE['filter'], 'note' => str_repeat('a', 16384)]]), 'state'];
        yield 'a state with a sort direction that is neither asc nor desc' => [new ContentLayoutOverviewViewUpdateRequest(state: [...self::STATE, 'sort' => ['field' => 'name', 'direction' => 'up']]), 'state[sort][direction]'];
    }

    /**
     * @return list<string> the property path of each violation
     */
    private function validate(ContentLayoutOverviewViewUpdateRequest $request): array
    {
        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($request);

        return array_values(array_unique(array_map(static fn (int $index): string => $violations->get($index)->getPropertyPath(), array_keys(iterator_to_array($violations)))));
    }
}
