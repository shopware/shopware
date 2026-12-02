<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\App\Lifecycle\Handler;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\Event\AppDeletedEvent;
use Shopware\Core\Framework\App\Lifecycle\Context\AppPersistContext;
use Shopware\Core\Framework\App\Lifecycle\Context\AppRemovalContext;
use Shopware\Core\Framework\App\Lifecycle\Handler\WebhookLifecycleHandler;
use Shopware\Core\Framework\App\Manifest\Xml\Webhook\Webhook;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseHelper\TestUser;
use Shopware\Core\Framework\Webhook\Service\WebhookManager;
use Shopware\Core\Framework\Webhook\Validation\WebhookTargetValidator;
use Shopware\Core\Framework\Webhook\WebhookCacheClearer;
use Shopware\Core\Framework\Webhook\WebhookCollection;
use Shopware\Core\Framework\Webhook\WebhookEntity;
use Shopware\Core\Test\Integration\Builder\Webhook\WebhookBuilder;
use Shopware\Core\Test\Stub\Framework\Util\StaticFilesystem;
use Shopware\Tests\Integration\Core\Framework\App\AppFixture;
use Shopware\Tests\Unit\Core\Framework\App\Manifest\ManifestFixture;

/**
 * @internal
 */
#[Package('framework')]
class WebhookLifecycleHandlerTest extends TestCase
{
    use IntegrationTestBehaviour;

    private WebhookLifecycleHandler $handler;

    private Connection $connection;

    private AppFixture $appFixture;

    protected function setUp(): void
    {
        $this->handler = static::getContainer()->get(WebhookLifecycleHandler::class);
        $this->connection = static::getContainer()->get(Connection::class);
        /** @var AppFixture $appFixture */
        $appFixture = static::getContainer()->get(AppFixture::class);
        $this->appFixture = $appFixture;
    }

    public function testPersistWebhooks(): void
    {
        $manifest = ManifestFixture::empty()->withWebhooks(
            Webhook::fromArray(['name' => 'hook1', 'url' => 'https://example.com/event/product-changed', 'event' => 'product.written', 'onlyLiveVersion' => false]),
            Webhook::fromArray(['name' => 'hook2', 'url' => 'https://example.com/event/category-changed', 'event' => 'category.written', 'onlyLiveVersion' => true]),
            Webhook::fromArray(['name' => 'hook3', 'url' => 'https://example.com/event/rule-changed', 'event' => 'rule.written', 'onlyLiveVersion' => false]),
        );
        $app = $this->appFixture->createApp($manifest);
        $context = new AppPersistContext($manifest, $app, Context::createDefaultContext(), new StaticFilesystem(), 'en-GB');

        $this->handler->install($context);

        $fromDb = $this->connection->fetchAllAssociative('SELECT * FROM webhook');

        static::assertCount(3, $fromDb);
        static::assertSame(
            ['1', '1', '1'],
            array_column($fromDb, 'active')
        );
        static::assertSame(
            ['0', '1', '0'],
            array_column($fromDb, 'only_live_version')
        );
        static::assertSame(
            ['app', 'app', 'app'],
            array_column($fromDb, 'owner_type')
        );
    }

    public function testDoesNotPersistManifestWebhooksWithoutAppSecret(): void
    {
        $manifest = ManifestFixture::empty()->withWebhooks(
            Webhook::fromArray(['name' => 'hook1', 'url' => 'https://example.com/event/product-changed', 'event' => 'product.written', 'onlyLiveVersion' => false]),
        );
        $app = $this->appFixture->createApp($manifest, null);
        $context = new AppPersistContext($manifest, $app, Context::createDefaultContext(), new StaticFilesystem(), 'en-GB');

        $this->handler->install($context);

        $fromDb = $this->connection->fetchAllAssociative('SELECT * FROM webhook');

        static::assertCount(0, $fromDb);
    }

    public function testRejectsManifestWebhookTargetDisallowedByNetworkPolicy(): void
    {
        $manifest = ManifestFixture::empty()->withWebhooks(
            Webhook::fromArray(['name' => 'hook1', 'url' => 'http://127.0.0.1:8088/webhook', 'event' => 'product.written', 'onlyLiveVersion' => false]),
        );
        $app = $this->appFixture->createApp($manifest);
        $context = new AppPersistContext($manifest, $app, Context::createDefaultContext(), new StaticFilesystem(), 'en-GB');
        $handler = new WebhookLifecycleHandler(
            $this->connection,
            static::getContainer()->get(WebhookCacheClearer::class),
            static::getContainer()->get(ClockInterface::class),
            new WebhookTargetValidator(false, []),
        );

        $this->expectExceptionObject(AppException::registrationFailed('test', 'Webhook target is not allowed.'));

        $handler->install($context);
    }

    public function testUpdates(): void
    {
        $manifest = ManifestFixture::empty()->withWebhooks(
            Webhook::fromArray(['name' => 'hook1', 'url' => 'https://example.com/event/product-changed', 'event' => 'product.written', 'onlyLiveVersion' => false]),
            Webhook::fromArray(['name' => 'hook2', 'url' => 'https://example.com/event/category-changed', 'event' => 'category.written', 'onlyLiveVersion' => true]),
            Webhook::fromArray(['name' => 'hook3', 'url' => 'https://example.com/event/rule-changed', 'event' => 'rule.written', 'onlyLiveVersion' => false]),
        );
        $app = $this->appFixture->createApp($manifest);
        $context = new AppPersistContext($manifest, $app, Context::createDefaultContext(), new StaticFilesystem(), 'en-GB');

        $this->handler->install($context);

        $fromDb = $this->connection->fetchAllAssociative('SELECT * FROM webhook');

        static::assertCount(3, $fromDb);

        $updatedManifest = ManifestFixture::empty()->withWebhooks(
            Webhook::fromArray(['name' => 'hook1', 'url' => 'https://example.com/new-url', 'event' => 'product.written', 'onlyLiveVersion' => false]),
            Webhook::fromArray(['name' => 'hook2', 'url' => 'https://example.com/new-url-2', 'event' => 'category.written', 'onlyLiveVersion' => true]),
            Webhook::fromArray(['name' => 'hook3', 'url' => 'https://example.com/new-url-3', 'event' => 'rule.written', 'onlyLiveVersion' => false]),
        );
        $contextUpdate = new AppPersistContext($updatedManifest, $app, Context::createDefaultContext(), new StaticFilesystem(), 'en-GB');

        $this->handler->update($contextUpdate);

        $fromDb = $this->connection->fetchAllAssociative('SELECT * FROM webhook');

        static::assertCount(3, $fromDb);
        static::assertSame(
            ['hook1', 'hook2', 'hook3'],
            array_column($fromDb, 'name')
        );
        static::assertSame(
            ['https://example.com/new-url', 'https://example.com/new-url-2', 'https://example.com/new-url-3'],
            array_column($fromDb, 'url')
        );
    }

    public function testUpdateLeavesActiveAndErrorCountToTheHealthModelUnderTheRework(): void
    {
        $manifest = ManifestFixture::empty()->withWebhooks(
            Webhook::fromArray(['name' => 'hook1', 'url' => 'https://example.com/event/product-changed', 'event' => 'product.written', 'onlyLiveVersion' => false]),
        );
        $app = $this->appFixture->createApp($manifest);
        $context = new AppPersistContext($manifest, $app, Context::createDefaultContext(), new StaticFilesystem(), 'en-GB');
        $this->handler->install($context);
        $this->connection->executeStatement('UPDATE webhook SET active = 0, error_count = 3 WHERE name = :name', ['name' => 'hook1']);

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function () use ($context): void {
            $this->handler->update($context);
        });

        static::assertSame(
            ['active' => 0, 'error_count' => 3],
            array_map(intval(...), (array) $this->connection->fetchAssociative('SELECT active, error_count FROM webhook WHERE name = :name', ['name' => 'hook1'])),
            'under the rework the health reset decides what an app update switches back on'
        );

        Feature::withFeatureDisabled('WEBHOOKS_REWORK', function () use ($context): void {
            $this->handler->update($context);
        });

        static::assertSame(
            ['active' => 1, 'error_count' => 0],
            array_map(intval(...), (array) $this->connection->fetchAssociative('SELECT active, error_count FROM webhook WHERE name = :name', ['name' => 'hook1'])),
            'with the flag off an app update switches its webhooks back on, as on trunk'
        );
    }

    public function testOldWebhooksAreDeleted(): void
    {
        $manifest = ManifestFixture::empty()->withWebhooks(
            Webhook::fromArray(['name' => 'hook1', 'url' => 'https://example.com/event/product-changed', 'event' => 'product.written', 'onlyLiveVersion' => false]),
            Webhook::fromArray(['name' => 'hook2', 'url' => 'https://example.com/event/category-changed', 'event' => 'category.written', 'onlyLiveVersion' => true]),
            Webhook::fromArray(['name' => 'hook3', 'url' => 'https://example.com/event/rule-changed', 'event' => 'rule.written', 'onlyLiveVersion' => false]),
        );
        $app = $this->appFixture->createApp($manifest);
        $context = new AppPersistContext($manifest, $app, Context::createDefaultContext(), new StaticFilesystem(), 'en-GB');

        $this->handler->install($context);

        $fromDb = $this->connection->fetchAllAssociative('SELECT * FROM webhook');

        static::assertCount(3, $fromDb);

        $reducedManifest = ManifestFixture::empty()->withWebhooks(
            Webhook::fromArray(['name' => 'hook1', 'url' => 'https://example.com/event/product-changed', 'event' => 'product.written', 'onlyLiveVersion' => false]),
            Webhook::fromArray(['name' => 'hook2', 'url' => 'https://example.com/event/category-changed', 'event' => 'category.written', 'onlyLiveVersion' => true]),
        );
        $contextReduced = new AppPersistContext($reducedManifest, $app, Context::createDefaultContext(), new StaticFilesystem(), 'en-GB');

        $this->handler->update($contextReduced);

        $fromDb = $this->connection->fetchAllAssociative('SELECT * FROM webhook');

        static::assertCount(2, $fromDb);
        static::assertSame(['hook1', 'hook2'], array_column($fromDb, 'name'));
    }

    public function testPersistClearsManagerCache(): void
    {
        $webhookManager = static::getContainer()->get(WebhookManager::class);

        // save first set of 2 webhooks
        $manifest = ManifestFixture::empty()->withWebhooks(
            Webhook::fromArray(['name' => 'hook1', 'url' => 'https://example.com/event/product-changed', 'event' => 'product.written', 'onlyLiveVersion' => false]),
            Webhook::fromArray(['name' => 'hook2', 'url' => 'https://example.com/event/category-changed', 'event' => 'category.written', 'onlyLiveVersion' => true]),
        );
        $app = $this->appFixture->createApp($manifest);
        $context = new AppPersistContext($manifest, $app, Context::createDefaultContext(), new StaticFilesystem(), 'en-GB');

        $this->handler->install($context);

        // trigger loading of webhooks
        $webhookManager->dispatch(new AppDeletedEvent('app-id', Context::createDefaultContext()));
        $webhookCache = (new \ReflectionProperty(WebhookManager::class, 'webhooks'))->getValue($webhookManager);

        static::assertCount(2, $webhookCache);

        // update webhooks with existing + new hook
        $fullManifest = ManifestFixture::empty()->withWebhooks(
            Webhook::fromArray(['name' => 'hook1', 'url' => 'https://example.com/event/product-changed', 'event' => 'product.written', 'onlyLiveVersion' => false]),
            Webhook::fromArray(['name' => 'hook2', 'url' => 'https://example.com/event/category-changed', 'event' => 'category.written', 'onlyLiveVersion' => true]),
            Webhook::fromArray(['name' => 'hook3', 'url' => 'https://example.com/event/rule-changed', 'event' => 'rule.written', 'onlyLiveVersion' => false]),
        );
        $contextFull = new AppPersistContext($fullManifest, $app, Context::createDefaultContext(), new StaticFilesystem(), 'en-GB');

        $this->handler->update($contextFull);

        // trigger loading of webhooks
        $webhookManager->dispatch(new AppDeletedEvent('app-id', Context::createDefaultContext()));
        $webhookCache = (new \ReflectionProperty(WebhookManager::class, 'webhooks'))->getValue($webhookManager);

        // should now be three
        static::assertCount(3, $webhookCache);
    }

    public function testUninstallDeletesWebhooksTheAppCreatedThroughTheApi(): void
    {
        $app = $this->appFixture->createApp(ManifestFixture::empty());
        $appWebhookId = WebhookBuilder::ownedByIntegration($app->getIntegrationId())->insert($this->connection);
        $userWebhookId = WebhookBuilder::ownedByUser(TestUser::createNewTestUser($this->connection)->getUserId())
            ->insert($this->connection);

        $this->handler->uninstall(new AppRemovalContext($app, Context::createDefaultContext()));

        static::assertNull($this->findWebhook($appWebhookId));
        static::assertTrue($this->findWebhook($userWebhookId)?->isActive());
    }

    public function testDeleteDeletesWebhooksTheAppCreatedThroughTheApi(): void
    {
        $app = $this->appFixture->createApp(ManifestFixture::empty());
        $appWebhookId = WebhookBuilder::ownedByIntegration($app->getIntegrationId())->insert($this->connection);

        $this->handler->delete(new AppRemovalContext($app, Context::createDefaultContext()));

        static::assertNull($this->findWebhook($appWebhookId));
    }

    private function findWebhook(string $webhookId): ?WebhookEntity
    {
        /** @var EntityRepository<WebhookCollection> $webhookRepository */
        $webhookRepository = static::getContainer()->get('webhook.repository');

        return $webhookRepository
            ->search(new Criteria([$webhookId]), Context::createDefaultContext())
            ->getEntities()
            ->first();
    }
}
