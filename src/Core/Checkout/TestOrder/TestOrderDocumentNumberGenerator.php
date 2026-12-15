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
 * Document numbers of test orders come from the order number, never from a document number range,
 * so testing documents burns no real number.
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
     * Returns `TEST-{orderNumber}` for the first document, then `TEST-{orderNumber}-2`, `-3` and so on:
     * the first number that no document uses yet, whatever its type.
     * Counting across types keeps renderers that number for another type, like the embedded e-invoices, unique too.
     * An order number that already starts with `TEST-` is used as it is, so the orders `10001` and `TEST-10001` share one sequence.
     * Nothing is reserved, so a preview computes the same number as the generation that follows it.
     */
    public function generate(OrderEntity $order, Context $context): string
    {
        $orderNumber = $order->getOrderNumber() ?? throw TestOrderException::testOrderWithoutOrderNumber($order->getId());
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
