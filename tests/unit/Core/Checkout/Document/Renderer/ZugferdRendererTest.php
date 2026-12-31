<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Document\Renderer;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Document\FileGenerator\FileTypes;
use Shopware\Core\Checkout\Document\Renderer\DocumentRendererConfig;
use Shopware\Core\Checkout\Document\Renderer\ZugferdRenderer;
use Shopware\Core\Checkout\Document\Service\DocumentConfigLoader;
use Shopware\Core\Checkout\Document\Struct\DocumentGenerateOperation;
use Shopware\Core\Checkout\Document\Zugferd\ZugferdBuilder;
use Shopware\Core\Checkout\Order\OrderCollection;
use Shopware\Core\Checkout\Order\OrderDefinition;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\NumberRange\ValueGenerator\NumberRangeValueGeneratorInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(ZugferdRenderer::class)]
class ZugferdRendererTest extends TestCase
{
    private const ORDER_ID = '0192b305fddb7347be83a311a82f0649';

    public function testSupports(): void
    {
        $renderer = new ZugferdRenderer(
            static::createStub(EntityRepository::class),
            static::createStub(Connection::class),
            static::createStub(ZugferdBuilder::class),
            static::createStub(EventDispatcherInterface::class),
            new DocumentConfigLoader(static::createStub(EntityRepository::class), static::createStub(EntityRepository::class)),
            static::createStub(NumberRangeValueGeneratorInterface::class),
            new NativeClock()
        );

        static::assertSame('zugferd_invoice', $renderer->supports());
    }

    public function testRender(): void
    {
        $order = new OrderEntity();
        $order->setId(self::ORDER_ID);
        $order->setSalesChannelId(Uuid::randomHex());

        $orderSearchResult = new EntitySearchResult(
            OrderDefinition::ENTITY_NAME,
            1,
            new OrderCollection([$order]),
            null,
            new Criteria(),
            Context::createDefaultContext()
        );

        $orderRepositoryMock = $this->createMock(EntityRepository::class);
        $orderRepositoryMock
            ->expects($this->once())
            ->method('search')
            ->willReturn($orderSearchResult);

        $orderRepositoryMock
            ->expects($this->once())
            ->method('createVersion')
            ->willReturn('new-order-version-id');

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects($this->once())
            ->method('fetchAllAssociative')
            ->willReturn([['language_id' => Defaults::LANGUAGE_SYSTEM, 'ids' => self::ORDER_ID]]);

        $builder = $this->createMock(ZugferdBuilder::class);
        $builder
            ->expects($this->once())
            ->method('buildDocumentWithType')
            ->willReturn('<?xml version="1.0" encoding="UTF-8"?>');

        $renderer = new ZugferdRenderer(
            $orderRepositoryMock,
            $connection,
            $builder,
            static::createStub(EventDispatcherInterface::class),
            new DocumentConfigLoader(static::createStub(EntityRepository::class), static::createStub(EntityRepository::class)),
            static::createStub(NumberRangeValueGeneratorInterface::class),
            new NativeClock()
        );

        $rendered = $renderer->render(
            [self::ORDER_ID => new DocumentGenerateOperation(self::ORDER_ID)],
            Context::createDefaultContext(),
            new DocumentRendererConfig()
        )->getOrderSuccess(self::ORDER_ID);

        static::assertNotNull($rendered);
        static::assertSame(FileTypes::XML, $rendered->getFileExtension());
        static::assertSame('application/xml', $rendered->getContentType());
        static::assertStringStartsWith('<?xml ', $rendered->getContent());
    }

    public function testRenderLoadsTheOrderInItsOwnLanguage(): void
    {
        $context = Context::createDefaultContext();
        $context->assign(['languageIdChain' => [Uuid::randomHex(), Defaults::LANGUAGE_SYSTEM]]);

        $order = new OrderEntity();
        $order->setId(self::ORDER_ID);
        $order->setSalesChannelId(Uuid::randomHex());
        $orderLanguageId = Uuid::randomHex();

        $languageIdChain = null;
        $orderRepository = static::createStub(EntityRepository::class);
        $orderRepository->method('createVersion')->willReturn(Uuid::randomHex());
        $orderRepository->method('search')->willReturnCallback(static function (Criteria $criteria, Context $context) use (&$languageIdChain, $order): EntitySearchResult {
            $languageIdChain = $context->getLanguageIdChain();

            return new EntitySearchResult(OrderDefinition::ENTITY_NAME, 1, new OrderCollection([$order]), null, $criteria, $context);
        });

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([
            ['language_id' => $orderLanguageId, 'parent_id' => null, 'ids' => self::ORDER_ID],
        ]);

        $renderer = new ZugferdRenderer(
            $orderRepository,
            $connection,
            static::createStub(ZugferdBuilder::class),
            static::createStub(EventDispatcherInterface::class),
            new DocumentConfigLoader(static::createStub(EntityRepository::class), static::createStub(EntityRepository::class)),
            static::createStub(NumberRangeValueGeneratorInterface::class),
            new NativeClock()
        );

        $renderer->render([self::ORDER_ID => new DocumentGenerateOperation(self::ORDER_ID)], $context, new DocumentRendererConfig());

        static::assertSame([$orderLanguageId, Defaults::LANGUAGE_SYSTEM], $languageIdChain);
    }

    public function testRenderEnablesInheritanceWithoutMutatingCallerContext(): void
    {
        $context = Context::createDefaultContext();
        static::assertFalse($context->considerInheritance());

        $order = new OrderEntity();
        $order->setId(self::ORDER_ID);
        $order->setSalesChannelId(Uuid::randomHex());

        $considerInheritance = null;
        $orderRepository = static::createStub(EntityRepository::class);
        $orderRepository->method('createVersion')->willReturn(Uuid::randomHex());
        $orderRepository->method('search')->willReturnCallback(static function (Criteria $criteria, Context $searchContext) use (&$considerInheritance, $order): EntitySearchResult {
            $considerInheritance = $searchContext->considerInheritance();

            return new EntitySearchResult(OrderDefinition::ENTITY_NAME, 1, new OrderCollection([$order]), null, $criteria, $searchContext);
        });

        $connection = static::createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([
            ['language_id' => Defaults::LANGUAGE_SYSTEM, 'parent_id' => null, 'ids' => self::ORDER_ID],
        ]);

        $renderer = new ZugferdRenderer(
            $orderRepository,
            $connection,
            static::createStub(ZugferdBuilder::class),
            static::createStub(EventDispatcherInterface::class),
            new DocumentConfigLoader(static::createStub(EntityRepository::class), static::createStub(EntityRepository::class)),
            static::createStub(NumberRangeValueGeneratorInterface::class),
            new NativeClock()
        );

        $renderer->render([self::ORDER_ID => new DocumentGenerateOperation(self::ORDER_ID)], $context, new DocumentRendererConfig());

        static::assertTrue($considerInheritance);
        static::assertFalse($context->considerInheritance());
    }
}
