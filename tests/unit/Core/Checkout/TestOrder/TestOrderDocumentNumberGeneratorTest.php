<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\TestOrder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\DocumentV2\DocumentCollection;
use Shopware\Core\Checkout\DocumentV2\DocumentEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\TestOrder\TestOrderDocumentNumberGenerator;
use Shopware\Core\Checkout\TestOrder\TestOrderException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\OrFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\PrefixFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(TestOrderDocumentNumberGenerator::class)]
class TestOrderDocumentNumberGeneratorTest extends TestCase
{
    #[DataProvider('orderNumberProvider')]
    public function testTheFirstDocumentOfTheOrderTakesTheOrderNumber(string $orderNumber): void
    {
        $generator = new TestOrderDocumentNumberGenerator(new StaticEntityRepository([new DocumentCollection()]));

        static::assertSame('TEST-10001', $generator->generate($this->order($orderNumber), Context::createDefaultContext()));
    }

    #[DataProvider('orderNumberProvider')]
    public function testTheNextDocumentGetsASuffixWhateverTypeTookTheNumber(string $orderNumber): void
    {
        $generator = new TestOrderDocumentNumberGenerator(new StaticEntityRepository([
            new DocumentCollection([$this->document('TEST-10001', 'zugferd_embedded_invoice')]),
        ]));

        static::assertSame('TEST-10001-2', $generator->generate($this->order($orderNumber), Context::createDefaultContext()));
    }

    public function testANumberFreedByADeletedDocumentIsUsedAgainInsteadOfCollidingWithALaterOne(): void
    {
        $generator = new TestOrderDocumentNumberGenerator(new StaticEntityRepository([
            new DocumentCollection([$this->document('TEST-10001-2'), $this->document('TEST-10001-3')]),
        ]));

        static::assertSame('TEST-10001', $generator->generate($this->order('10001'), Context::createDefaultContext()));
    }

    #[DataProvider('orderNumberProvider')]
    public function testOnlyNumbersDerivedFromTheOrderNumberAreLookedUp(string $orderNumber): void
    {
        $generator = new TestOrderDocumentNumberGenerator(new StaticEntityRepository([
            static function (Criteria $criteria): DocumentCollection {
                static::assertEquals(
                    [new OrFilter([new EqualsFilter('documentNumber', 'TEST-10001'), new PrefixFilter('documentNumber', 'TEST-10001-')])],
                    $criteria->getFilters(),
                );

                return new DocumentCollection();
            },
        ]));

        static::assertSame('TEST-10001', $generator->generate($this->order($orderNumber), Context::createDefaultContext()));
    }

    public function testAnOrderWithoutNumberIsRejected(): void
    {
        $order = new OrderEntity();
        $order->setId('order-id');

        $generator = new TestOrderDocumentNumberGenerator(new StaticEntityRepository([]));

        $this->expectExceptionObject(TestOrderException::testOrderWithoutOrderNumber('order-id'));

        $generator->generate($order, Context::createDefaultContext());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function orderNumberProvider(): iterable
    {
        yield 'an order number from the regular range gets the prefix' => ['10001'];
        yield 'an order number that already has the prefix is not prefixed again' => ['TEST-10001'];
    }

    private function order(string $orderNumber): OrderEntity
    {
        $order = new OrderEntity();
        $order->setId(Uuid::randomHex());
        $order->setOrderNumber($orderNumber);
        $order->setIsTest(true);

        return $order;
    }

    private function document(string $documentNumber, string $typeName = 'invoice'): DocumentEntity
    {
        $document = new DocumentEntity();
        $document->setId(Uuid::randomHex());
        $document->setDocumentNumber($documentNumber);
        $document->setTypeName($typeName);

        return $document;
    }
}
