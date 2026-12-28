<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Customer\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Checkout\Customer\Service\CustomerAccountLookup;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CustomerAccountLookup::class)]
class CustomerAccountLookupTest extends TestCase
{
    public function testFindsActiveAccountsAvailableInTheCurrentChannel(): void
    {
        $customers = StaticEntityRepository::of(CustomerCollection::class, [['customer-id']]);
        $context = Generator::generateSalesChannelContext();
        $lookup = new CustomerAccountLookup($customers);

        static::assertSame('customer-id', $lookup->findId('test@test.dev', $context));
        $criteria = $customers->searchedCriteria[0];
        static::assertSame(1, $criteria->getLimit());
        static::assertEquals([new FieldSorting('createdAt', FieldSorting::DESCENDING)], $criteria->getSorting());
        static::assertEquals([
            new EqualsFilter('customer.active', 1),
            new EqualsFilter('customer.email', 'test@test.dev'),
            new EqualsFilter('customer.guest', 0),
            new MultiFilter(MultiFilter::CONNECTION_OR, [
                new EqualsFilter('customer.boundSalesChannelId', null),
                new EqualsFilter('customer.boundSalesChannelId', $context->getSalesChannelId()),
            ]),
        ], $criteria->getFilters());
    }
}
