<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Customer\Service;

use Shopware\Core\Checkout\Customer\CustomerCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\MultiFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\SalesChannelContext;

/**
 * @internal
 */
#[Package('checkout')]
final readonly class CustomerAccountLookup
{
    /**
     * @param EntityRepository<CustomerCollection> $customerRepository
     */
    public function __construct(private EntityRepository $customerRepository)
    {
    }

    public function findId(string $email, SalesChannelContext $context): ?string
    {
        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter('customer.active', 1))
            ->addFilter(new EqualsFilter('customer.email', $email))
            ->addFilter(new EqualsFilter('customer.guest', 0))
            ->addFilter(new MultiFilter(MultiFilter::CONNECTION_OR, [
                new EqualsFilter('customer.boundSalesChannelId', null),
                new EqualsFilter('customer.boundSalesChannelId', $context->getSalesChannelId()),
            ]))
            // Match AccountService::fetchCustomer() when multiple accounts share an email.
            ->addSorting(new FieldSorting('createdAt', FieldSorting::DESCENDING))
            ->setLimit(1);

        return $this->customerRepository->searchIds($criteria, $context->getContext())->firstId();
    }
}
