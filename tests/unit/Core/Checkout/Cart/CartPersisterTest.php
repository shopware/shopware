<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Cart;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Statement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\CartCompressor;
use Shopware\Core\Checkout\Cart\CartPersister;
use Shopware\Core\Checkout\Cart\CartSerializationCleaner;
use Shopware\Core\Checkout\Cart\Event\CartSavedEvent;
use Shopware\Core\Checkout\Cart\Event\CartVerifyPersistEvent;
use Shopware\Core\Checkout\Cart\Exception\CartTokenNotFoundException;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\CheckoutPermissions;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\Exception\DecorationPatternException;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Stub\EventDispatcher\CollectingEventDispatcher;
use Symfony\Component\Clock\NativeClock;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(CartPersister::class)]
class CartPersisterTest extends TestCase
{
    public function testDecorated(): void
    {
        $cartSerializationCleaner = static::createStub(CartSerializationCleaner::class);
        $connection = static::createStub(Connection::class);
        $persister = new CartPersister($connection, new CollectingEventDispatcher(), $cartSerializationCleaner, new CartCompressor(false, 'gzip'), new NativeClock());
        $this->expectException(DecorationPatternException::class);
        $persister->getDecorated();
    }

    public function testLoadWithUnserializationTypeError(): void
    {
        $cartSerializationCleaner = static::createStub(CartSerializationCleaner::class);
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('fetchAssociative')
            ->willReturn(['payload' => 'invalid serialized data', 'rule_ids' => null, 'compressed' => 0]);

        $cartCompressor = $this->createMock(CartCompressor::class);
        $cartCompressor->expects($this->once())
            ->method('unserialize')
            ->with('invalid serialized data', 0)
            ->willThrowException(new \TypeError('Unserialization failed'));

        $persister = new CartPersister($connection, new CollectingEventDispatcher(), $cartSerializationCleaner, $cartCompressor, new NativeClock());

        $this->expectException(CartTokenNotFoundException::class);
        $persister->load('token', Generator::generateSalesChannelContext());
    }

    public function testSavePersistsNewCartAndDispatchesSavedEvent(): void
    {
        $cart = new Cart('token');
        $cart->add(new LineItem('line-item', 'test'));

        $bound = [];
        $statement = $this->createMock(Statement::class);
        $statement->method('bindValue')->willReturnCallback(static function (string|int $key, mixed $value) use (&$bound): void {
            $bound[$key] = $value;
        });
        $statement->expects($this->once())
            ->method('executeStatement')
            ->willReturn(1);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('prepare')
            ->with(static::stringContains('INSERT INTO `cart`'))
            ->willReturn($statement);

        $eventDispatcher = new CollectingEventDispatcher();
        $cartSerializationCleaner = static::createStub(CartSerializationCleaner::class);
        $persister = new CartPersister($connection, $eventDispatcher, $cartSerializationCleaner, new CartCompressor(false, 'gzip'), new NativeClock());

        $persister->save($cart, Generator::generateSalesChannelContext());

        static::assertTrue($cart->isPersisted());
        static::assertIsInt($bound['revision'] ?? null);
        static::assertGreaterThan(0, $bound['revision']);
        static::assertSame($bound['revision'], $cart->getRevision());
        static::assertCount(2, $eventDispatcher->getEvents());
        static::assertInstanceOf(CartVerifyPersistEvent::class, $eventDispatcher->getEvents()[0]);
        static::assertInstanceOf(CartSavedEvent::class, $eventDispatcher->getEvents()[1]);
    }

    public function testSaveOfEmptiedPersistedCartResetsPersistedState(): void
    {
        $cart = new Cart('token');
        $cart->setPersisted(true);
        $cart->setRevision(2);

        $statement = $this->createMock(Statement::class);
        $statement->expects($this->once())
            ->method('executeStatement')
            ->willReturn(1);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('prepare')
            ->with(static::stringContains('DELETE FROM `cart`'))
            ->willReturn($statement);

        $cartSerializationCleaner = static::createStub(CartSerializationCleaner::class);
        $persister = new CartPersister($connection, new CollectingEventDispatcher(), $cartSerializationCleaner, new CartCompressor(false, 'gzip'), new NativeClock());

        $persister->save($cart, Generator::generateSalesChannelContext());

        static::assertFalse($cart->isPersisted());
        static::assertSame(0, $cart->getRevision());
    }

    public function testSaveWithSkipCartPersistencePermissionLeavesStorageUntouched(): void
    {
        // an emptied cart would fall into the delete branch without the permission
        $cart = new Cart('token');
        $cart->setPersisted(true);
        $cart->setBehavior(new CartBehavior([CheckoutPermissions::SKIP_CART_PERSISTENCE => true]));

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())
            ->method('prepare');

        $eventDispatcher = new CollectingEventDispatcher();
        $cartSerializationCleaner = static::createStub(CartSerializationCleaner::class);
        $persister = new CartPersister($connection, $eventDispatcher, $cartSerializationCleaner, new CartCompressor(false, 'gzip'), new NativeClock());

        $persister->save($cart, Generator::generateSalesChannelContext());

        static::assertTrue($cart->isPersisted());
        static::assertCount(1, $eventDispatcher->getEvents());
        static::assertContainsOnlyInstancesOf(CartVerifyPersistEvent::class, $eventDispatcher->getEvents());
    }

    public function testSaveDoesNotDispatchSavedEventWhenPersistedCartUpdateAffectsZeroRows(): void
    {
        $cart = new Cart('token');
        $cart->add(new LineItem('line-item', 'test'));
        $cart->setPersisted(true);
        $cart->setRevision(3);
        $cart->setOptimisticSave(true);

        $bound = [];
        $statement = $this->createMock(Statement::class);
        $statement->method('bindValue')->willReturnCallback(static function (string|int $key, mixed $value) use (&$bound): void {
            $bound[$key] = $value;
        });
        $statement->expects($this->once())
            ->method('executeStatement')
            ->willReturn(0);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('prepare')
            ->with(static::logicalAnd(
                static::stringContains('UPDATE `cart`'),
                static::stringContains('AND `revision` = :revision'),
            ))
            ->willReturn($statement);

        $eventDispatcher = new CollectingEventDispatcher();
        $cartSerializationCleaner = static::createStub(CartSerializationCleaner::class);
        $persister = new CartPersister($connection, $eventDispatcher, $cartSerializationCleaner, new CartCompressor(false, 'gzip'), new NativeClock());

        $persister->save($cart, Generator::generateSalesChannelContext());

        static::assertSame(3, $bound['revision'] ?? null);
        static::assertTrue($cart->isPersisted());
        static::assertSame(3, $cart->getRevision());
        static::assertCount(1, $eventDispatcher->getEvents());
        static::assertContainsOnlyInstancesOf(CartVerifyPersistEvent::class, $eventDispatcher->getEvents());
    }

    public function testOptimisticInsertDoesNotDispatchSavedEventOnDuplicateKey(): void
    {
        $cart = new Cart('token');
        $cart->add(new LineItem('line-item', 'test'));
        $cart->setOptimisticSave(true);

        $statement = $this->createMock(Statement::class);
        $statement->expects($this->once())
            ->method('executeStatement')
            ->willReturn(0);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('prepare')
            ->with(static::stringContains('ON DUPLICATE KEY UPDATE `revision` = `revision`'))
            ->willReturn($statement);

        $eventDispatcher = new CollectingEventDispatcher();
        $persister = new CartPersister($connection, $eventDispatcher, static::createStub(CartSerializationCleaner::class), new CartCompressor(false, 'gzip'), new NativeClock());

        $persister->save($cart, Generator::generateSalesChannelContext());

        static::assertFalse($cart->isPersisted());
        static::assertSame(0, $cart->getRevision());
        static::assertCount(1, $eventDispatcher->getEvents());
        static::assertContainsOnlyInstancesOf(CartVerifyPersistEvent::class, $eventDispatcher->getEvents());
    }

    public function testOptimisticEmptyUnpersistedCartSkipsDelete(): void
    {
        $cart = new Cart('token');
        $cart->setOptimisticSave(true);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('prepare');

        $persister = new CartPersister($connection, new CollectingEventDispatcher(), static::createStub(CartSerializationCleaner::class), new CartCompressor(false, 'gzip'), new NativeClock());

        $persister->save($cart, Generator::generateSalesChannelContext());

        static::assertFalse($cart->isPersisted());
    }

    public function testNonOptimisticDuplicateKeyInsertSetsPositiveRevisionWithoutQuery(): void
    {
        $cart = new Cart('token');
        $cart->add(new LineItem('line-item', 'test'));

        $bound = [];
        $statement = $this->createMock(Statement::class);
        $statement->method('bindValue')->willReturnCallback(static function (string|int $key, mixed $value) use (&$bound): void {
            $bound[$key] = $value;
        });
        $statement->expects($this->once())
            ->method('executeStatement')
            ->willReturn(2);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('prepare')
            ->with(static::stringContains('INSERT INTO `cart`'))
            ->willReturn($statement);
        $connection->expects($this->never())->method('fetchOne');

        $persister = new CartPersister($connection, new CollectingEventDispatcher(), static::createStub(CartSerializationCleaner::class), new CartCompressor(false, 'gzip'), new NativeClock());

        $persister->save($cart, Generator::generateSalesChannelContext());

        static::assertTrue($cart->isPersisted());
        static::assertIsInt($bound['revision'] ?? null);
        static::assertSame($bound['revision'], $cart->getRevision());
    }

    public function testLoadReadsRevisionFromDatabase(): void
    {
        $storedCart = new Cart('token');
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('fetchAssociative')
            ->with(static::stringContains('`cart`.`revision`'))
            ->willReturn([
                'payload' => serialize($storedCart),
                'rule_ids' => json_encode([], \JSON_THROW_ON_ERROR),
                'compressed' => 0,
                'revision' => 7,
            ]);

        $persister = new CartPersister($connection, new CollectingEventDispatcher(), static::createStub(CartSerializationCleaner::class), new CartCompressor(false, 'gzip'), new NativeClock());

        $loaded = $persister->load('token', Generator::generateSalesChannelContext());

        static::assertTrue($loaded->isPersisted());
        static::assertSame(7, $loaded->getRevision());
    }
}
