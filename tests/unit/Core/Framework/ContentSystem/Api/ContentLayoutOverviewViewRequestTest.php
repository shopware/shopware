<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Api\ContentLayoutOverviewViewRequest;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ContentLayoutOverviewViewRequest::class)]
class ContentLayoutOverviewViewRequestTest extends TestCase
{
    private const STATE = [
        'baseView' => 'all',
        'filter' => ['kinds' => ['landing_page'], 'statuses' => ['published'], 'recent' => false, 'unused' => true],
        'sort' => ['field' => 'name', 'direction' => 'asc'],
        'columns' => ['status', 'created'],
    ];

    /**
     * @param array<string, mixed> $state
     */
    #[DataProvider('validRequestProvider')]
    #[TestDox('accepts $_dataName')]
    public function testAcceptsAValidRequest(string $name, array $state): void
    {
        static::assertSame([], $this->validate(new ContentLayoutOverviewViewRequest($name, $state)));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function validRequestProvider(): iterable
    {
        $filter = self::STATE['filter'];

        yield 'a view with filters, a sort order and columns' => ['Offline pages', self::STATE];
        yield 'a name of 255 characters' => [str_repeat('a', 255), self::STATE];
        yield 'a view that keeps the sort order and the columns of the Overview' => ['Everything', [...self::STATE, 'sort' => null, 'columns' => null]];
        yield 'a view without a filter value and without a column' => ['Names only', [...self::STATE, 'filter' => [...$filter, 'kinds' => [], 'statuses' => []], 'columns' => []]];
        yield 'a view that sorts downwards' => ['Latest', [...self::STATE, 'sort' => ['field' => 'lastEdit', 'direction' => 'desc']]];
        yield 'a filter the server does not know' => ['Legal', [...self::STATE, 'filter' => [...$filter, 'labels' => ['legal']]]];
        yield 'a state of 10 levels' => ['Nested', [...self::STATE, 'filter' => [...$filter, 'nested' => self::nest(8)]]];
    }

    /**
     * @param array<string, mixed> $state
     */
    #[DataProvider('invalidRequestProvider')]
    #[TestDox('rejects $_dataName')]
    public function testRejectsAnInvalidRequest(string $name, array $state, string $propertyPath): void
    {
        static::assertSame([$propertyPath], $this->validate(new ContentLayoutOverviewViewRequest($name, $state)));
    }

    /**
     * @return iterable<string, array{string, array<mixed>, string}>
     */
    public static function invalidRequestProvider(): iterable
    {
        $filter = self::STATE['filter'];

        yield 'an empty name' => ['', self::STATE, 'name'];
        yield 'a name of only spaces' => ['   ', self::STATE, 'name'];
        yield 'a name longer than 255 characters' => [str_repeat('a', 256), self::STATE, 'name'];
        yield 'a name of 255 characters between spaces, which are stored with it' => [' ' . str_repeat('a', 255) . ' ', self::STATE, 'name'];
        yield 'a state without the view it starts from' => ['Offline pages', array_diff_key(self::STATE, ['baseView' => true]), 'state[baseView]'];
        yield 'a view to start from that is no text' => ['Offline pages', [...self::STATE, 'baseView' => 1], 'state[baseView]'];
        yield 'an empty view to start from' => ['Offline pages', [...self::STATE, 'baseView' => ''], 'state[baseView]'];
        yield 'a view to start from that is longer than 64 characters' => ['Offline pages', [...self::STATE, 'baseView' => str_repeat('a', 65)], 'state[baseView]'];
        yield 'a state without filters' => ['Offline pages', array_diff_key(self::STATE, ['filter' => true]), 'state[filter]'];
        yield 'filters that are null' => ['Offline pages', [...self::STATE, 'filter' => null], 'state[filter]'];
        yield 'filters that are no map' => ['Offline pages', [...self::STATE, 'filter' => 'unused'], 'state[filter]'];
        yield 'a filter without the kinds' => ['Offline pages', [...self::STATE, 'filter' => array_diff_key($filter, ['kinds' => true])], 'state[filter][kinds]'];
        yield 'kinds that are null' => ['Offline pages', [...self::STATE, 'filter' => [...$filter, 'kinds' => null]], 'state[filter][kinds]'];
        yield 'kinds that are no list' => ['Offline pages', [...self::STATE, 'filter' => [...$filter, 'kinds' => ['a' => 'product']]], 'state[filter][kinds]'];
        yield 'a status that is no text' => ['Offline pages', [...self::STATE, 'filter' => [...$filter, 'statuses' => [1]]], 'state[filter][statuses][0]'];
        yield 'a filter for the last edit that is neither on nor off' => ['Offline pages', [...self::STATE, 'filter' => [...$filter, 'recent' => 1]], 'state[filter][recent]'];
        yield 'a filter without the one for unused items' => ['Offline pages', [...self::STATE, 'filter' => array_diff_key($filter, ['unused' => true])], 'state[filter][unused]'];
        yield 'a state without a sort order' => ['Offline pages', array_diff_key(self::STATE, ['sort' => true]), 'state[sort]'];
        yield 'a sort order that is no map' => ['Offline pages', [...self::STATE, 'sort' => 'name'], 'state[sort]'];
        yield 'a sort order without a field' => ['Offline pages', [...self::STATE, 'sort' => ['direction' => 'asc']], 'state[sort][field]'];
        yield 'a sort direction that is neither asc nor desc' => ['Offline pages', [...self::STATE, 'sort' => ['field' => 'name', 'direction' => 'ASC']], 'state[sort][direction]'];
        yield 'a sort order with a field the server does not know' => ['Offline pages', [...self::STATE, 'sort' => ['field' => 'name', 'direction' => 'asc', 'nulls' => 'last']], 'state[sort][nulls]'];
        yield 'a state without columns' => ['Offline pages', array_diff_key(self::STATE, ['columns' => true]), 'state[columns]'];
        yield 'columns that are no list' => ['Offline pages', [...self::STATE, 'columns' => 'status,created'], 'state[columns]'];
        yield 'a column that is no text' => ['Offline pages', [...self::STATE, 'columns' => ['status', null]], 'state[columns][1]'];
        yield 'more than 50 columns' => ['Offline pages', [...self::STATE, 'columns' => array_fill(0, 51, 'status')], 'state[columns]'];
        yield 'more than 50 statuses' => ['Offline pages', [...self::STATE, 'filter' => [...$filter, 'statuses' => array_fill(0, 51, 'published')]], 'state[filter][statuses]'];
        yield 'a state of more than 16384 bytes' => ['Offline pages', [...self::STATE, 'filter' => [...$filter, 'note' => str_repeat('a', ContentLayoutOverviewViewRequest::MAX_STATE_BYTES)]], 'state'];
        yield 'a state with a field the server does not know' => ['Offline pages', [...self::STATE, 'displayMode' => 'grid'], 'state[displayMode]'];
        yield 'a filter with a number that JSON cannot encode' => ['Offline pages', [...self::STATE, 'filter' => [...$filter, 'size' => \INF]], 'state'];
        yield 'a state of more than 10 levels' => ['Offline pages', [...self::STATE, 'filter' => [...$filter, 'nested' => self::nest(9)]], 'state'];
    }

    /**
     * @return array<mixed> a list with `$levels` levels, the innermost with one number
     */
    private static function nest(int $levels): array
    {
        $nested = json_decode(str_repeat('[', $levels) . '1' . str_repeat(']', $levels), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($nested);

        return $nested;
    }

    /**
     * @return list<string> the property path of each violation
     */
    private function validate(ContentLayoutOverviewViewRequest $request): array
    {
        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($request);

        return array_values(array_unique(array_map(static fn (int $index): string => $violations->get($index)->getPropertyPath(), array_keys(iterator_to_array($violations)))));
    }
}
