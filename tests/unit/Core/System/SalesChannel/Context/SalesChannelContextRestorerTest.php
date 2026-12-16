<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\SalesChannel\Context;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\CartRuleLoader;
use Shopware\Core\Checkout\Cart\Order\OrderConverter;
use Shopware\Core\Content\Flow\Dispatching\Action\SendMailAction;
use Shopware\Core\Content\MailTemplate\Subscriber\MailSendSubscriberConfig;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Context\AbstractSalesChannelContextFactory;
use Shopware\Core\System\SalesChannel\Context\SalesChannelContextRestorer;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\Test\Generator;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SalesChannelContextRestorer::class)]
class SalesChannelContextRestorerTest extends TestCase
{
    public function testRestoreByCustomerKeepsTheStatesAndExtensionsOfTheGivenContext(): void
    {
        $result = static::createStub(Result::class);
        $result->method('fetchAssociative')->willReturn([
            'language_id' => Uuid::randomHex(),
            'customer_group_id' => Uuid::randomHex(),
            'sales_channel_id' => Uuid::randomHex(),
        ]);

        $connection = static::createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->method('createQueryBuilder')->willReturnCallback(static fn (): QueryBuilder => new QueryBuilder($connection));
        $connection->method('executeQuery')->willReturn($result);

        $factory = static::createStub(AbstractSalesChannelContextFactory::class);
        $factory->method('create')->willReturnCallback(
            static fn (): SalesChannelContext => Generator::generateSalesChannelContext(baseContext: Context::createDefaultContext())
        );

        $restorer = new SalesChannelContextRestorer(
            $factory,
            static::createStub(CartRuleLoader::class),
            static::createStub(OrderConverter::class),
            static::createStub(EntityRepository::class),
            $connection,
            new EventDispatcher(),
        );

        $mailConfig = new MailSendSubscriberConfig(true);
        $context = Context::createDefaultContext();
        $context->addState('test-state');
        $context->addExtension(SendMailAction::MAIL_CONFIG_EXTENSION, $mailConfig);

        $restoredContext = $restorer->restoreByCustomer(Uuid::randomHex(), $context)->getContext();

        static::assertTrue($restoredContext->hasState('test-state'));
        static::assertSame($mailConfig, $restoredContext->getExtension(SendMailAction::MAIL_CONFIG_EXTENSION));
    }
}
