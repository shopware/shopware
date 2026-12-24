<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\TestOrder;

use Shopware\Core\Checkout\DocumentV2\DocumentCollection;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\PrefixFilter;
use Shopware\Core\Framework\Log\Package;

/**
 * Keeps test orders from using up numbers of the document number ranges.
 *
 * @final
 */
#[Package('checkout')]
class TestOrderDocumentNumberGenerator
{
    final public const PREFIX = 'TEST-';

    /**
     * @internal
     *
     * @param EntityRepository<DocumentCollection> $documentRepository
     */
    public function __construct(private readonly EntityRepository $documentRepository)
    {
    }

    /**
     * Returns the first free one of `TEST-{orderNumber}`, `TEST-{orderNumber}-2`, `-3` and so on.
     * An order without an order number counts with its id.
     * It counts across document types, because e-invoices share the numbers of invoices,
     * and across orders, because `10001` and `TEST-10001` share one sequence.
     * Nothing is reserved: until the document is saved, the next call returns the same number.
     */
    public function generate(OrderEntity $order, Context $context): string
    {
        $orderNumber = $order->getOrderNumber() ?? $order->getId();
        $base = str_starts_with($orderNumber, self::PREFIX) ? $orderNumber : self::PREFIX . $orderNumber;

        $criteria = (new Criteria())
            ->addFilter(new OrFilter([
                new EqualsFilter('documentNumber', $base),
                new PrefixFilter('documentNumber', $base . '-'),
            ]));

        $usedNumbers = [];
        foreach ($this->documentRepository->search($criteria, $context)->getEntities() as $document) {
            $usedNumbers[(string) $document->getDocumentNumber()] = true;
        }

        $number = $base;
        for ($suffix = 2; isset($usedNumbers[$number]); ++$suffix) {
            $number = $base . '-' . $suffix;
        }

        return $number;
    }
}
