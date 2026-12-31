<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Cart;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Statement;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\AbstractCartPersister;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartBehavior;
use Shopware\Core\Checkout\Cart\CartCompressor;
use Shopware\Core\Checkout\Cart\CartPersister;
use Shopware\Core\Checkout\Cart\CartSerializationCleaner;
use Shopware\Core\Checkout\Cart\Delivery\DeliveryProcessor;
use Shopware\Core\Checkout\Cart\Event\CartSavedEvent;
use Shopware\Core\Checkout\Cart\Event\CartVerifyPersistEvent;
use Shopware\Core\Checkout\Cart\Exception\CartTokenNotFoundException;
use Shopware\Core\Checkout\Cart\LineItem\LineItem;
use Shopware\Core\Checkout\Cart\LineItem\LineItemCollection;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\QuantityPriceDefinition;
use Shopware\Core\Checkout\Cart\SalesChannel\CartService;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\CheckoutPermissions;
use Shopware\Core\Content\Product\Cart\ProductNotFoundError;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Assert\Serialization;
use Shopware\Core\Test\Generator;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
#[Package('checkout')]
class CartPersisterTest extends TestCase
{
    use IntegrationTestBehaviour;

    public function testLoadWithNotExistingToken(): void
    {
        $connection = $this->createMock(Connection::class);
        $cartSerializationCleaner = static::createStub(CartSerializationCleaner::class);
        $eventDispatcher = new EventDispatcher();
        $connection->expects($this->once())
            ->method('fetchAssociative')
            ->willReturn(false);

        $persister = new CartPersister($connection, $eventDispatcher, $cartSerializationCleaner, new CartCompressor(false, 'gzip'), new NativeClock());

        $e = null;

        try {
            $persister->load('not_existing_token', Generator::generateSalesChannelContext());
        } catch (\Exception $e) {
        }

        static::assertInstanceOf(CartTokenNotFoundException::class, $e);
        static::assertSame('not_existing_token', $e->getParameter('token'));
    }

    public function testLoadWithExistingToken(): void
    {
        $connection = $this->createMock(Connection::class);
        $cartSerializationCleaner = static::createStub(CartSerializationCleaner::class);
        $eventDispatcher = new EventDispatcher();
        $connection->expects($this->once())
            ->method('fetchAssociative')
            ->willReturn(
                ['payload' => serialize(new Cart('existing')), 'rule_ids' => json_encode([]), 'compressed' => 0, 'revision' => 4]
            );

        $persister = new CartPersister($connection, $eventDispatcher, $cartSerializationCleaner, new CartCompressor(false, 'gzip'), new NativeClock());
        $cart = $persister->load('existing', Generator::generateSalesChannelContext());

        $expected = new Cart('existing');
        $expected->setPersisted(true);
        $expected->setRevision(4);

        static::assertEquals($expected, $cart);
    }

    public function testEmptyCartShouldNotBeSaved(): void
    {
        $connection = $this->createMock(Connection::class);
        $cartSerializationCleaner = static::createStub(CartSerializationCleaner::class);

        $eventDispatcher = new EventDispatcher();

        // Cart should be deleted (in case it exists).
        // Cart should not be inserted or updated.
        $this->expectSqlQuery($connection, 'DELETE FROM `cart`');

        $persister = new CartPersister($connection, $eventDispatcher, $cartSerializationCleaner, new CartCompressor(false, 'gzip'), new NativeClock());

        $cart = new Cart('existing');

        $persister->save($cart, Generator::generateSalesChannelContext());
    }

    public function testEmptyCartWithManualShippingCostsExtensionIsSaved(): void
    {
        $cart = new Cart('existing');
        $cart->addExtension(
            DeliveryProcessor::MANUAL_SHIPPING_COSTS,
            new CalculatedPrice(
                20.0,
                20.0,
                new CalculatedTaxCollection(),
                new TaxRuleCollection()
            )
        );

        static::getContainer()->get(CartPersister::class)
            ->save($cart, $this->getSalesChannelContext($cart->getToken()));

        $token = static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT token FROM cart WHERE token = :token', ['token' => $cart->getToken()]);

        static::assertNotFalse($token);
    }

    public function testEmptyCartWithCustomerCommentIsSaved(): void
    {
        $cart = new Cart('existing');
        $cart->setCustomerComment('Foo');

        static::getContainer()->get(CartPersister::class)
            ->save($cart, $this->getSalesChannelContext($cart->getToken()));

        $token = static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT token FROM cart WHERE token = :token', ['token' => $cart->getToken()]);

        static::assertNotFalse($token);
    }

    public function testSaveWithItems(): void
    {
        $cart = new Cart('existing');
        $cart->add(
            (new LineItem('A', 'test'))
                ->setPrice(new CalculatedPrice(0, 0, new CalculatedTaxCollection(), new TaxRuleCollection()))
                ->setLabel('test')
        );

        static::getContainer()->get(CartPersister::class)
            ->save($cart, $this->getSalesChannelContext($cart->getToken()));

        $token = static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT token FROM cart WHERE token = :token', ['token' => $cart->getToken()]);

        static::assertNotFalse($token);
    }

    public function testSavingExistingCartDoesNotRecreateDeletedCart(): void
    {
        $cart = new Cart('existing');
        $cart->add(
            (new LineItem('A', 'test'))
                ->setPrice(new CalculatedPrice(0, 0, new CalculatedTaxCollection(), new TaxRuleCollection()))
                ->setLabel('test')
        );

        $persister = static::getContainer()->get(CartPersister::class);
        $context = $this->getSalesChannelContext($cart->getToken());

        $persister->save($cart, $context);
        $persister->delete($cart->getToken(), $context);
        $persister->save($cart, $context);

        $token = static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT token FROM cart WHERE token = :token', ['token' => $cart->getToken()]);

        static::assertFalse($token);
    }

    public function testExistsReflectsStoredCart(): void
    {
        $cart = new Cart('existing');
        $cart->add(
            (new LineItem('A', 'test'))
                ->setPrice(new CalculatedPrice(0, 0, new CalculatedTaxCollection(), new TaxRuleCollection()))
                ->setLabel('test')
        );

        $persister = static::getContainer()->get(CartPersister::class);
        $context = $this->getSalesChannelContext($cart->getToken());

        static::assertFalse($persister->exists($cart->getToken(), $context));

        $persister->save($cart, $context);

        static::assertTrue($persister->exists($cart->getToken(), $context));

        $persister->delete($cart->getToken(), $context);

        static::assertFalse($persister->exists($cart->getToken(), $context));
    }

    public function testRetokenizedCartIsInsertedUnderTheNewToken(): void
    {
        $cart = new Cart(Uuid::randomHex());
        $cart->add(
            (new LineItem('A', 'test'))
                ->setPrice(new CalculatedPrice(0, 0, new CalculatedTaxCollection(), new TaxRuleCollection()))
                ->setLabel('test')
        );

        $persister = static::getContainer()->get(CartPersister::class);
        $persister->save($cart, $this->getSalesChannelContext($cart->getToken()));

        $loaded = $persister->load($cart->getToken(), $this->getSalesChannelContext($cart->getToken()));

        // extensions hand a persisted cart a new token and store it elsewhere, e.g. as a quote payload
        $detachedToken = Uuid::randomHex();
        $loaded->setToken($detachedToken);

        $detached = Serialization::assertUnserializedInstanceOf(Cart::class, serialize($loaded));
        static::assertInstanceOf(Cart::class, $detached);

        $persister->save($detached, $this->getSalesChannelContext($detachedToken));

        $connection = static::getContainer()->get(Connection::class);

        static::assertSame($detachedToken, $connection->fetchOne(
            'SELECT token FROM cart WHERE token = :token',
            ['token' => $detachedToken]
        ));
        static::assertSame($cart->getToken(), $connection->fetchOne(
            'SELECT token FROM cart WHERE token = :token',
            ['token' => $cart->getToken()]
        ));
    }

    public function testRecalculatingARetokenizedCartWritesItUnderTheNewToken(): void
    {
        $cart = new Cart(Uuid::randomHex());
        $cart->add(
            (new LineItem('A', LineItem::CUSTOM_LINE_ITEM_TYPE))
                ->setPriceDefinition(new QuantityPriceDefinition(10.0, new TaxRuleCollection()))
                ->setLabel('test')
        );

        $persister = static::getContainer()->get(CartPersister::class);
        $persister->save($cart, $this->getSalesChannelContext($cart->getToken()));

        $loaded = $persister->load($cart->getToken(), $this->getSalesChannelContext($cart->getToken()));

        $newToken = Uuid::randomHex();
        $loaded->setToken($newToken);

        // Processor::process() carries the persisted state over, so a stale one loses the write here
        static::getContainer()->get(CartService::class)
            ->recalculate($loaded, $this->getSalesChannelContext($newToken));

        static::assertSame($newToken, static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT token FROM cart WHERE token = :token',
            ['token' => $newToken]
        ));
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed
     */
    public function testRecalculationCartShouldNotBeSaved(): void
    {
        Feature::skipTestIfActive('v6.8.0.0', $this);

        $cartBehavior = new CartBehavior([], true, true);

        $cart = new Cart('existing');
        $cart->setBehavior($cartBehavior);
        $cart->add(
            (new LineItem('A', 'test'))
                ->setPrice(new CalculatedPrice(0, 0, new CalculatedTaxCollection(), new TaxRuleCollection()))
                ->setLabel('test')
        );

        static::getContainer()->get(CartPersister::class)
            ->save($cart, $this->getSalesChannelContext($cart->getToken()));

        $token = static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT token FROM cart WHERE token = :token', ['token' => $cart->getToken()]);

        static::assertFalse($token);
    }

    public function testSkipPersistenceCartShouldNotBeSaved(): void
    {
        $cartBehavior = new CartBehavior([CheckoutPermissions::SKIP_CART_PERSISTENCE => true], true);

        $cart = new Cart('existing');
        $cart->setBehavior($cartBehavior);
        $cart->add(
            (new LineItem('A', 'test'))
                ->setPrice(new CalculatedPrice(0, 0, new CalculatedTaxCollection(), new TaxRuleCollection()))
                ->setLabel('test')
        );

        static::getContainer()->get(CartPersister::class)
            ->save($cart, $this->getSalesChannelContext($cart->getToken()));

        $token = static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT token FROM cart WHERE token = :token', ['token' => $cart->getToken()]);

        static::assertFalse($token);
    }

    public function testCartSavedEventIsFired(): void
    {
        $caughtEvent = null;
        EventHookDispatcher::fromContainer(static::getContainer())->on(CartSavedEvent::class, static function (CartSavedEvent $event) use (&$caughtEvent): void {
            $caughtEvent = $event;
        });

        $cart = new Cart('existing');
        $cart->add(
            (new LineItem('A', 'test'))
                ->setPrice(new CalculatedPrice(0, 0, new CalculatedTaxCollection(), new TaxRuleCollection()))
                ->setLabel('test')
        );

        static::getContainer()->get(CartPersister::class)
            ->save($cart, $this->getSalesChannelContext($cart->getToken()));

        $token = static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT token FROM cart WHERE token = :token', ['token' => $cart->getToken()]);

        static::assertNotFalse($token);

        static::assertInstanceOf(CartSavedEvent::class, $caughtEvent);
        static::assertCount(1, $caughtEvent->getCart()->getLineItems());
        $firstLineItem = $caughtEvent->getCart()->getLineItems()->first();
        static::assertInstanceOf(LineItem::class, $firstLineItem);
        static::assertSame('test', $firstLineItem->getLabel());
    }

    public function testCartCanBeUnserialized(): void
    {
        Serialization::assertUnserializedInstanceOf(Cart::class, (string) file_get_contents(__DIR__ . '/fixtures/cart.blob'));
    }

    public function testCartVerifyPersistEventIsFiredAndNotPersisted(): void
    {
        $connection = $this->createMock(Connection::class);
        $cartSerializationCleaner = static::createStub(CartSerializationCleaner::class);
        $eventDispatcher = new EventDispatcher();

        $this->expectSqlQuery($connection, 'DELETE FROM `cart`');

        $caughtEvent = null;
        $this->addEventListener($eventDispatcher, CartVerifyPersistEvent::class, static function (CartVerifyPersistEvent $event) use (&$caughtEvent): void {
            $caughtEvent = $event;
        });

        $persister = new CartPersister($connection, $eventDispatcher, $cartSerializationCleaner, new CartCompressor(false, 'gzip'), new NativeClock());

        $cart = new Cart('existing');

        $persister->save(
            $cart,
            $this->getSalesChannelContext($cart->getToken())
        );
        static::assertInstanceOf(CartVerifyPersistEvent::class, $caughtEvent, CartVerifyPersistEvent::class . ' did not run');
        static::assertFalse($caughtEvent->shouldBePersisted());
        static::assertCount(0, $caughtEvent->getCart()->getLineItems());
    }

    public function testCartVerifyPersistEventIsFiredAndPersisted(): void
    {
        $caughtEvent = null;
        EventHookDispatcher::fromContainer(static::getContainer())->on(CartVerifyPersistEvent::class, static function (CartVerifyPersistEvent $event) use (&$caughtEvent): void {
            $caughtEvent = $event;
        });

        $cart = new Cart('existing');
        $cart->addLineItems(new LineItemCollection([
            new LineItem(Uuid::randomHex(), LineItem::PROMOTION_LINE_ITEM_TYPE, Uuid::randomHex(), 1),
        ]));

        static::getContainer()->get(CartPersister::class)
            ->save($cart, $this->getSalesChannelContext($cart->getToken()));

        $token = static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT token FROM cart WHERE token = :token', ['token' => $cart->getToken()]);

        static::assertNotFalse($token);

        static::assertInstanceOf(CartVerifyPersistEvent::class, $caughtEvent);
        static::assertTrue($caughtEvent->shouldBePersisted());
        static::assertCount(1, $caughtEvent->getCart()->getLineItems());
    }

    public function testCartVerifyPersistEventIsFiredAndModified(): void
    {
        $caughtEvent = null;
        EventHookDispatcher::fromContainer(static::getContainer())->on(CartVerifyPersistEvent::class, static function (CartVerifyPersistEvent $event) use (&$caughtEvent): void {
            $caughtEvent = $event;
            $event->setShouldPersist(false);
        });

        $cart = new Cart('existing');
        $cart->addLineItems(new LineItemCollection([
            new LineItem(Uuid::randomHex(), LineItem::PROMOTION_LINE_ITEM_TYPE, Uuid::randomHex(), 1),
        ]));

        static::getContainer()->get(CartPersister::class)
            ->save($cart, $this->getSalesChannelContext($cart->getToken()));

        $token = static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT token FROM cart WHERE token = :token', ['token' => $cart->getToken()]);

        static::assertFalse($token);

        static::assertInstanceOf(CartVerifyPersistEvent::class, $caughtEvent);
        static::assertFalse($caughtEvent->shouldBePersisted());
        static::assertCount(1, $caughtEvent->getCart()->getLineItems());
    }

    public function testPrune(): void
    {
        static::getContainer()->get(Connection::class)->executeStatement('DELETE FROM cart');

        $ids = new IdsCollection();

        $now = new \DateTimeImmutable();

        $this->createCart($ids->create('cart-1'), $now);

        $expiredDate1 = $now->modify(\sprintf('-%d day', 121));
        $this->createCart($ids->create('cart-2'), $expiredDate1);

        $this->createCart($ids->create('cart-3'), $expiredDate1, $now);

        $expiredDate2 = $now->modify(\sprintf('-%d day', 122));
        $this->createCart($ids->create('cart-4'), $expiredDate2, $expiredDate1);

        static::getContainer()->get(CartPersister::class)->prune(30);

        $carts = static::getContainer()->get(Connection::class)
            ->fetchFirstColumn('SELECT token FROM cart');

        static::assertCount(2, $carts);
        static::assertContains($ids->get('cart-1'), $carts);
        static::assertContains($ids->get('cart-3'), $carts);
    }

    public function testSaveCartWithoutErrorCleanup(): void
    {
        $cart = new Cart('existing');
        $cart->add(
            (new LineItem('A', 'test'))
                ->setPrice(new CalculatedPrice(0, 0, new CalculatedTaxCollection(), new TaxRuleCollection()))
                ->setLabel('test')
        );

        $cart->addErrors(new ProductNotFoundError(Uuid::randomHex()));

        $context = $this->getSalesChannelContext($cart->getToken());
        $cartPersister = static::getContainer()->get(CartPersister::class);
        $cartPersister->save($cart, $context);

        $cart = $cartPersister->load($cart->getToken(), $context);

        static::assertNotCount(0, $cart->getLineItems());
        static::assertCount(0, $cart->getErrors());
    }

    public function testSaveCartWithPersistCartErrorPermission(): void
    {
        $cart = new Cart('existing');
        $cart->add(
            (new LineItem('A', 'test'))
                ->setPrice(new CalculatedPrice(0, 0, new CalculatedTaxCollection(), new TaxRuleCollection()))
                ->setLabel('test')
        );

        $cart->setBehavior(new CartBehavior([
            AbstractCartPersister::PERSIST_CART_ERROR_PERMISSION => true,
        ]));

        $productId = Uuid::randomHex();
        $cart->addErrors(new ProductNotFoundError($productId));

        $context = $this->getSalesChannelContext($cart->getToken());
        $cartPersister = static::getContainer()->get(CartPersister::class);
        $cartPersister->save($cart, $context);

        $cart = $cartPersister->load($cart->getToken(), $context);

        static::assertNotCount(0, $cart->getLineItems());
        static::assertNotCount(0, $cart->getErrors());

        $error = $cart->getErrors()->first();
        static::assertInstanceOf(ProductNotFoundError::class, $error);
        static::assertEquals(['id' => $productId], $error->getParameters());
    }

    public function testStaleOptimisticReadSaveDoesNotOverwriteNewerCartAndSkipsSavedEvent(): void
    {
        $token = Uuid::randomHex();
        $context = $this->getSalesChannelContext($token);
        $persister = static::getContainer()->get(CartPersister::class);

        $initial = $this->createCartWithItem($token, 'initial');
        $persister->save($initial, $context);
        $initialRevision = $initial->getRevision();
        static::assertGreaterThan(0, $initialRevision);

        $staleRead = $persister->load($token, $context);
        $freshMutation = $persister->load($token, $context);

        $freshMutation->add($this->createTestLineItem('added-by-fresh'));
        $persister->save($freshMutation, $context);
        static::assertSame($initialRevision + 1, $freshMutation->getRevision());

        $savedEvents = 0;
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            CartSavedEvent::class,
            static function () use (&$savedEvents): void {
                ++$savedEvents;
            }
        );

        $staleRead->setOptimisticSave(true);
        $persister->save($staleRead, $context);

        static::assertSame(0, $savedEvents);
        static::assertSame($initialRevision, $staleRead->getRevision());

        $reloaded = $persister->load($token, $context);
        static::assertSame($initialRevision + 1, $reloaded->getRevision());
        static::assertTrue($reloaded->has('added-by-fresh'));
    }

    public function testMutationAfterConcurrentReadSavePersists(): void
    {
        $token = Uuid::randomHex();
        $context = $this->getSalesChannelContext($token);
        $persister = static::getContainer()->get(CartPersister::class);

        $initial = $this->createCartWithItem($token, 'initial');
        $persister->save($initial, $context);
        $initialRevision = $initial->getRevision();

        $readCart = $persister->load($token, $context);
        $mutationCart = $persister->load($token, $context);

        $readCart->setOptimisticSave(true);
        $persister->save($readCart, $context);
        static::assertSame($initialRevision + 1, $readCart->getRevision());

        $mutationCart->add($this->createTestLineItem('added-after-read'));
        $persister->save($mutationCart, $context);

        $reloaded = $persister->load($token, $context);
        static::assertSame($initialRevision + 2, $reloaded->getRevision());
        static::assertTrue($reloaded->has('added-after-read'));
    }

    public function testTwoMutationsOnSameCartInstanceBothPersist(): void
    {
        $token = Uuid::randomHex();
        $context = $this->getSalesChannelContext($token);
        $persister = static::getContainer()->get(CartPersister::class);

        $cart = $this->createCartWithItem($token, 'first');
        $persister->save($cart, $context);
        $initialRevision = $cart->getRevision();

        $cart = $persister->load($token, $context);
        $copyOne = clone $cart;
        $copyOne->add($this->createTestLineItem('second'));
        $persister->save($copyOne, $context);

        $cart->add($this->createTestLineItem('third'));
        $persister->save($cart, $context);

        $reloaded = $persister->load($token, $context);
        static::assertSame($initialRevision + 2, $reloaded->getRevision());
        static::assertTrue($reloaded->has('first'));
        static::assertTrue($reloaded->has('third'));
    }

    public function testStaleOptimisticEmptyCartDoesNotDeleteNewerCart(): void
    {
        $token = Uuid::randomHex();
        $context = $this->getSalesChannelContext($token);
        $persister = static::getContainer()->get(CartPersister::class);

        $initial = $this->createCartWithItem($token, 'initial');
        $persister->save($initial, $context);
        $initialRevision = $initial->getRevision();

        $staleRead = $persister->load($token, $context);
        $freshMutation = $persister->load($token, $context);

        $freshMutation->add($this->createTestLineItem('keep-me'));
        $persister->save($freshMutation, $context);

        $staleRead->getLineItems()->clear();
        $staleRead->setOptimisticSave(true);
        $persister->save($staleRead, $context);

        static::assertTrue($staleRead->isPersisted());
        static::assertSame($initialRevision, $staleRead->getRevision());

        $reloaded = $persister->load($token, $context);
        static::assertSame($initialRevision + 1, $reloaded->getRevision());
        static::assertTrue($reloaded->has('keep-me'));
    }

    public function testOptimisticUpdateSucceedsOnLegacyZeroRevisionRow(): void
    {
        $token = Uuid::randomHex();
        $context = $this->getSalesChannelContext($token);
        $persister = static::getContainer()->get(CartPersister::class);

        $cart = $this->createCartWithItem($token, 'legacy');
        $persister->save($cart, $context);
        static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE `cart` SET `revision` = 0 WHERE `token` = :token',
            ['token' => $token]
        );

        $loaded = $persister->load($token, $context);
        static::assertSame(0, $loaded->getRevision());

        $loaded->add($this->createTestLineItem('updated'));
        $loaded->setOptimisticSave(true);
        $persister->save($loaded, $context);

        $reloaded = $persister->load($token, $context);
        static::assertSame(1, $reloaded->getRevision());
        static::assertTrue($reloaded->has('updated'));
    }

    public function testOptimisticInsertDoesNotOverwriteExistingCart(): void
    {
        $token = Uuid::randomHex();
        $context = $this->getSalesChannelContext($token);
        $persister = static::getContainer()->get(CartPersister::class);

        $existing = $this->createCartWithItem($token, 'existing');
        $persister->save($existing, $context);
        $existingRevision = $existing->getRevision();

        $savedEvents = 0;
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            CartSavedEvent::class,
            static function () use (&$savedEvents): void {
                ++$savedEvents;
            }
        );

        $staleNew = $this->createCartWithItem($token, 'stale-new');
        $staleNew->setOptimisticSave(true);
        $persister->save($staleNew, $context);

        static::assertSame(0, $savedEvents);
        static::assertFalse($staleNew->isPersisted());
        static::assertSame(0, $staleNew->getRevision());

        $reloaded = $persister->load($token, $context);
        static::assertSame($existingRevision, $reloaded->getRevision());
        static::assertTrue($reloaded->has('existing'));
        static::assertFalse($reloaded->has('stale-new'));
    }

    public function testCartVerifyPersistListenerChangingTokenStillSavesNewCart(): void
    {
        $oldToken = Uuid::randomHex();
        $newToken = Uuid::randomHex();
        $oldContext = $this->getSalesChannelContext($oldToken);
        $newContext = $this->getSalesChannelContext($newToken);
        $persister = static::getContainer()->get(CartPersister::class);

        $cart = $this->createCartWithItem($oldToken, 'initial');
        $persister->save($cart, $oldContext);

        $loaded = $persister->load($oldToken, $oldContext);
        $savedEvents = 0;

        EventHookDispatcher::fromContainer(static::getContainer())->on(
            CartVerifyPersistEvent::class,
            static function (CartVerifyPersistEvent $event) use ($newToken): void {
                $event->getCart()->setToken($newToken);
            }
        );
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            CartSavedEvent::class,
            static function () use (&$savedEvents): void {
                ++$savedEvents;
            }
        );

        $persister->save($loaded, $newContext);

        static::assertSame(1, $savedEvents);
        static::assertTrue($persister->exists($newToken, $newContext));
        static::assertTrue($persister->load($newToken, $newContext)->has('initial'));
    }

    public function testStaleReadDoesNotOverwriteRecreatedCartAfterDelete(): void
    {
        $token = Uuid::randomHex();
        $context = $this->getSalesChannelContext($token);
        $persister = static::getContainer()->get(CartPersister::class);

        $initial = $this->createCartWithItem($token, 'old-item');
        $persister->save($initial, $context);

        $staleRead = $persister->load($token, $context);
        $persister->delete($token, $context);

        $recreated = $this->createCartWithItem($token, 'new-item');
        $persister->save($recreated, $context);

        $staleRead->setOptimisticSave(true);
        $persister->save($staleRead, $context);

        $reloaded = $persister->load($token, $context);
        static::assertSame($recreated->getRevision(), $reloaded->getRevision());
        static::assertTrue($reloaded->has('new-item'));
        static::assertFalse($reloaded->has('old-item'));
    }

    private function createCartWithItem(string $token, string $itemId): Cart
    {
        $cart = new Cart($token);
        $cart->add($this->createTestLineItem($itemId));

        return $cart;
    }

    private function createTestLineItem(string $id): LineItem
    {
        return (new LineItem($id, 'test'))
            ->setPrice(new CalculatedPrice(10, 10, new CalculatedTaxCollection(), new TaxRuleCollection()))
            ->setLabel($id);
    }

    private function getSalesChannelContext(string $token): SalesChannelContext
    {
        return static::getContainer()
            ->get(SalesChannelContextFactory::class)
            ->create($token, TestDefaults::SALES_CHANNEL);
    }

    private function expectSqlQuery(MockObject $connection, string $beginOfSql): void
    {
        $connection->expects($this->once())
            ->method('prepare')
            ->with(
                static::callback(static fn (string $sql): bool => \str_starts_with(\trim($sql), $beginOfSql))
            )
            ->willReturnCallback(static fn (string $sql): Statement => static::getContainer()->get(Connection::class)->prepare($sql));
    }

    private function createCart(string $token, \DateTimeImmutable $date, ?\DateTimeImmutable $updatedAt = null): void
    {
        $cart = [
            'token' => $token,
            'payload' => '',
            'rule_ids' => json_encode([]),
            'created_at' => $updatedAt?->format(Defaults::STORAGE_DATE_TIME_FORMAT) ?? $date->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ];

        static::getContainer()->get(Connection::class)
            ->insert('cart', $cart);
    }
}
