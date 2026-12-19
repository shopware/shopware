<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use GuzzleHttp\Psr7\Response;
use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Content\Mail\Service\MailSender;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Cache\InvalidateCacheEvent;
use Shopware\Core\Framework\Api\Sync\SyncService;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWriteEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Context\McpContextProvider;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolErrorMapper;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;
use Shopware\Core\Framework\Mcp\Tool\EntityDeleteTool;
use Shopware\Core\Framework\Mcp\Tool\EntitySyncTool;
use Shopware\Core\Framework\Mcp\Tool\EntityUpsertTool;
use Shopware\Core\Framework\Mcp\Tool\McpToolResponse;
use Shopware\Core\Framework\Mcp\Validation\McpWritePayloadValidator;
use Shopware\Core\Framework\Mcp\Write\McpRecordExistence;
use Shopware\Core\Framework\MessageQueue\AsyncMessageInterface;
use Shopware\Core\Framework\MessageQueue\Middleware\DryRunMiddleware;
use Shopware\Core\Framework\Test\TestCaseBase\BasicTestDataBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\QueueTestBehaviour;
use Shopware\Core\Framework\Util\DryRunScope;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Webhook\Service\WebhookManager;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Integration\Builder\Webhook\WebhookBuilder;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Tests\Integration\Core\Framework\App\GuzzleTestClientBehaviour;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * A dry-run runs the real write in a transaction and rolls it back, so no effect of the write may leave the
 * database: no webhook, no message, no cache invalidation, no listener of the written events.
 *
 * Every case is paired with the same write outside of a dry-run in the same setup. Without the pair a listener that
 * is switched off globally would let the dry-run case pass. The effects are checked after the rollback and after the
 * worker and the webhook outbox were drained, because delayed work is where an effect escapes.
 *
 * @internal
 */
#[Package('framework')]
class McpDryRunSideEffectsTest extends TestCase
{
    use BasicTestDataBehaviour;
    use GuzzleTestClientBehaviour;
    use QueueTestBehaviour;

    private Connection $connection;

    private EventHookDispatcher $eventDispatcher;

    private Context $context;

    private EntityUpsertTool $upsertTool;

    private EntityDeleteTool $deleteTool;

    private EntitySyncTool $syncTool;

    private int $writtenEvents = 0;

    private int $successCallbacks = 0;

    private int $cacheInvalidations = 0;

    private int $preWriteMessages = 0;

    private int $sentMails = 0;

    /**
     * Rows of the database queue the worker found, counted before it consumed them.
     */
    private int $queuedMessages = 0;

    private MailSender $mailSender;

    private InMemoryTransport $nonTransactionalTransport;

    private MessageBusInterface $nonTransactionalBus;

    protected function setUp(): void
    {
        $container = static::getContainer();

        $this->connection = $container->get(Connection::class);
        $this->eventDispatcher = EventHookDispatcher::fromContainer($container);
        $this->context = Context::createDefaultContext();

        foreach (['webhook_stream', 'webhook_delivery', 'webhook_event_log', 'webhook'] as $table) {
            $this->connection->executeStatement('DELETE FROM ' . $table);
        }

        $contextProvider = static::createStub(McpContextProvider::class);
        $contextProvider->method('getContext')->willReturn($this->context);

        $registry = $container->get(DefinitionInstanceRegistry::class);
        $this->upsertTool = new EntityUpsertTool($registry, $contextProvider, $this->connection, $container->get(McpWritePayloadValidator::class), $container->get(McpRecordExistence::class), $container->get('event_dispatcher'));
        $this->deleteTool = new EntityDeleteTool($registry, $contextProvider, $this->connection);
        $this->syncTool = new EntitySyncTool(
            $container->get(SyncService::class),
            $registry,
            $contextProvider,
            $this->connection,
            $container->get(McpWritePayloadValidator::class),
            $container->get(McpToolErrorMapper::class),
        );

        // Redis and AMQP are not part of the database transaction, an in-memory transport behaves the same way
        $this->nonTransactionalTransport = new InMemoryTransport();
        $this->nonTransactionalBus = new MessageBus([
            new DryRunMiddleware(),
            new SendMessageMiddleware(new SendersLocator(
                [NonTransactionalMessage::class => ['redis']],
                new ServiceLocator(['redis' => fn (): InMemoryTransport => $this->nonTransactionalTransport])
            )),
        ]);

        // the mailer sends synchronously and not through the message bus, so only MailSender can hold it back
        $mailer = new class($this->sentMails) implements MailerInterface {
            public function __construct(private int &$sentMails)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                ++$this->sentMails;
            }
        };
        $this->mailSender = new MailSender(
            $mailer,
            static::createStub(FilesystemOperator::class),
            $container->get(SystemConfigService::class),
            0,
            new NullLogger(),
            0,
            null,
            false
        );

        $this->listen(EntityWrittenContainerEvent::class, function (): void {
            ++$this->writtenEvents;
        });
        $this->listen(InvalidateCacheEvent::class, function (): void {
            ++$this->cacheInvalidations;
        });
        $this->listen(EntityWriteEvent::class, function (EntityWriteEvent $event): void {
            $event->addSuccess(function (): void {
                ++$this->successCallbacks;
            });

            // a listener of a pre-write event queues work, like the media deletion does for the files
            $this->nonTransactionalBus->dispatch(new NonTransactionalMessage());
            ++$this->preWriteMessages;

            $this->mailSender->send((new Email())->from('shop@example.com')->to('customer@example.com')->subject('Product written')->text('written'));
        });

        $this->createWebhooks();
    }

    protected function tearDown(): void
    {
        static::getContainer()->get(WebhookManager::class)->clearInternalWebhookCache();
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function webhookRework(): iterable
    {
        yield 'WEBHOOKS_REWORK off' => [false];
        yield 'WEBHOOKS_REWORK on' => [true];
    }

    #[DataProvider('webhookRework')]
    public function testDryRunUpsertLeavesNoEffectBehindAndThePairedWriteDoes(bool $rework): void
    {
        $this->withRework($rework, function (): void {
            $result = ($this->upsertTool)('product', $this->encode([$this->product()]), true);

            static::assertFalse($result->isError(), (string) $result->error?->message);
            static::assertGreaterThan(0, $this->preWriteMessages, 'the pre-write listener ran, so the middleware and the mail sender had work to drop');
            $this->drainDelayedWork();
            $this->assertNoEffect();
        });
    }

    #[DataProvider('webhookRework')]
    public function testPairedUpsertWithoutDryRunEmitsTheEffects(bool $rework): void
    {
        $this->withRework($rework, function (): void {
            $product = $this->product();
            $result = ($this->upsertTool)('product', $this->encode([$product]), false);

            static::assertFalse($result->isError(), (string) $result->error?->message);
            $this->drainDelayedWork();

            static::assertSame(1, $this->writtenEvents, 'the written events reach their listeners');
            static::assertSame(1, $this->successCallbacks, 'the success callbacks of the write run');
            static::assertGreaterThanOrEqual(1, $this->cacheInvalidations, 'the cache is invalidated');
            static::assertCount(1, $this->nonTransactionalTransport->getSent(), 'the message reaches the transport');
            static::assertSame(1, $this->sentMails, 'the mail reaches the mailer');
            static::assertSame(2, $this->getRequestCount(), 'the app webhook and the webhook of the user are delivered');
            static::assertSame(
                2,
                (int) $this->connection->fetchOne('SELECT COUNT(*) FROM webhook_event_log'),
                'the outbox holds both deliveries'
            );
            static::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM product WHERE id = :id', ['id' => Uuid::fromHexToBytes($product['id'])]));
        });
    }

    #[DataProvider('webhookRework')]
    public function testDryRunDeleteLeavesNoEffectBehindAndThePairedDeleteDoes(bool $rework): void
    {
        $this->withRework($rework, function (): void {
            $product = $this->product();
            ($this->upsertTool)('product', $this->encode([$product]), false);
            $this->drainDelayedWork();
            $this->resetEffects();

            $result = ($this->deleteTool)('product', $this->encode([$product['id']]), true);

            static::assertFalse($result->isError(), (string) $result->error?->message);
            static::assertGreaterThan(0, $this->preWriteMessages, 'the pre-write listener ran');
            $this->drainDelayedWork();
            $this->assertNoEffect();
            static::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM product WHERE id = :id', ['id' => Uuid::fromHexToBytes($product['id'])]), 'the product is still there');

            $result = ($this->deleteTool)('product', $this->encode([$product['id']]), false);

            static::assertFalse($result->isError(), (string) $result->error?->message);
            $this->drainDelayedWork();
            static::assertSame(1, $this->writtenEvents);
            static::assertSame(1, $this->sentMails);
            static::assertSame(2, $this->getRequestCount());
            static::assertCount(1, $this->nonTransactionalTransport->getSent());
        });
    }

    /**
     * The Sync tool runs a whole batch in one dry-run. The earlier records are written before the last one fails,
     * and nothing of them may have left the transaction.
     */
    #[DataProvider('webhookRework')]
    public function testBatchWhoseLastRecordFailsLeavesNoEffectOfTheEarlierRecords(bool $rework): void
    {
        $this->withRework($rework, function (): void {
            $batch = new BatchTool($this->connection, static::getContainer()->get('product.repository'), $this->context);
            $first = $this->product();
            $second = $this->product();
            $invalid = ['id' => Uuid::randomHex(), 'name' => 'no price, no tax, no number'];

            try {
                $batch->dryRun([$first, $second, $invalid]);
                static::fail('the invalid last record fails the batch');
            } catch (WriteException) {
                // rethrown after the rollback, see McpToolResponse::executeWithDryRunResult()
            }

            static::assertGreaterThan(0, $this->preWriteMessages, 'the pre-write listener ran');
            $this->drainDelayedWork();
            $this->assertNoEffect();
            static::assertSame(0, (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM product WHERE id IN (:ids)',
                ['ids' => [Uuid::fromHexToBytes($first['id']), Uuid::fromHexToBytes($second['id'])]],
                ['ids' => ArrayParameterType::STRING]
            ), 'the earlier records are rolled back');

            $result = $batch->dryRun([$first, $second]);

            static::assertFalse($result->isError(), (string) $result->error?->message);
            $this->drainDelayedWork();
            $this->assertNoEffect();
        });
    }

    #[DataProvider('webhookRework')]
    public function testPairedBatchWithoutDryRunEmitsTheEffectsOfEveryRecord(bool $rework): void
    {
        $this->withRework($rework, function (): void {
            $batch = new BatchTool($this->connection, static::getContainer()->get('product.repository'), $this->context);

            $batch->write([$this->product(), $this->product()]);
            $this->drainDelayedWork();

            static::assertSame(2, $this->writtenEvents);
            static::assertSame(4, $this->getRequestCount(), 'two records, two webhooks each');
            static::assertCount(2, $this->nonTransactionalTransport->getSent());
            static::assertSame(2, $this->sentMails);
        });
    }

    /**
     * The Sync tool runs the whole batch in one dry-run. The delete of the second operation and the writes of the
     * first one must leave nothing behind either.
     */
    #[DataProvider('webhookRework')]
    public function testDryRunSyncOfAMixedBatchLeavesNoEffectBehindAndThePairedWriteDoes(bool $rework): void
    {
        $this->withRework($rework, function (): void {
            $existing = $this->product();
            ($this->upsertTool)('product', $this->encode([$existing]), false);
            $this->drainDelayedWork();
            $this->resetEffects();

            $new = $this->product();
            $operations = $this->encode([
                ['key' => 'create', 'entity' => 'product', 'action' => 'upsert', 'payload' => [$new]],
                ['key' => 'remove', 'entity' => 'product', 'action' => 'delete', 'payload' => [['id' => $existing['id']]]],
            ]);

            $result = ($this->syncTool)($operations, true);
            static::assertFalse($result->isError(), (string) $result->error?->message);
            static::assertIsArray($result->data);
            static::assertContains(['entity' => 'product', 'ids' => [$new['id']], 'operation' => 'insert'], $result->data['results']);
            static::assertContains(['entity' => 'product', 'ids' => [$existing['id']], 'operation' => 'delete'], $result->data['results']);
            $this->drainDelayedWork();
            $this->assertNoEffect();
            static::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM product WHERE id = :id', ['id' => Uuid::fromHexToBytes($new['id'])]), 'the new product is rolled back');
            static::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM product WHERE id = :id', ['id' => Uuid::fromHexToBytes($existing['id'])]), 'the deleted product is back');

            $result = ($this->syncTool)($operations, false);
            static::assertFalse($result->isError(), (string) $result->error?->message);
            $this->drainDelayedWork();
            static::assertSame(1, $this->writtenEvents, 'the written event of the sync reaches its listeners');
            static::assertGreaterThanOrEqual(1, $this->cacheInvalidations, 'the cache is invalidated');
            static::assertCount(1, $this->nonTransactionalTransport->getSent(), 'the message reaches the transport');
            static::assertGreaterThanOrEqual(2, $this->getRequestCount(), 'the webhooks of the write are delivered');
            static::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM product WHERE id = :id', ['id' => Uuid::fromHexToBytes($new['id'])]));
            static::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM product WHERE id = :id', ['id' => Uuid::fromHexToBytes($existing['id'])]));
        });
    }

    /**
     * The last record passes the validation of the DAL and fails in the database, on the foreign key of an unknown
     * manufacturer. So the earlier records are written in the transaction and the pre-write listeners run before it fails.
     */
    #[DataProvider('webhookRework')]
    public function testSyncBatchWhoseLastRecordFailsLeavesNoEffectOfTheEarlierOperations(bool $rework): void
    {
        $this->withRework($rework, function (): void {
            $first = $this->product();
            $second = $this->product();
            $unknownManufacturer = [...$this->product(), 'manufacturerId' => Uuid::randomHex()];
            $operations = $this->encode([
                ['key' => 'first', 'entity' => 'product', 'action' => 'upsert', 'payload' => [$first]],
                ['key' => 'second', 'entity' => 'product', 'action' => 'upsert', 'payload' => [$second, $unknownManufacturer]],
            ]);

            $result = ($this->syncTool)($operations, true);
            static::assertTrue($result->isError(), 'the last record fails the batch in the database');
            static::assertNotNull($result->error);
            static::assertSame(McpToolError::REFERENCE_NOT_FOUND, $result->error->code);
            static::assertGreaterThan(0, $this->preWriteMessages, 'the batch reached the database, the pre-write listener ran');
            $this->drainDelayedWork();
            $this->assertNoEffect();
            static::assertSame(0, (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM product WHERE id IN (:ids)',
                ['ids' => [Uuid::fromHexToBytes($first['id']), Uuid::fromHexToBytes($second['id']), Uuid::fromHexToBytes($unknownManufacturer['id'])]],
                ['ids' => ArrayParameterType::STRING]
            ), 'the earlier records are rolled back');

            // without the invalid record the same batch is a success, still without an effect
            $valid = $this->encode([
                ['key' => 'first', 'entity' => 'product', 'action' => 'upsert', 'payload' => [$first]],
                ['key' => 'second', 'entity' => 'product', 'action' => 'upsert', 'payload' => [$second]],
            ]);
            $result = ($this->syncTool)($valid, true);
            static::assertFalse($result->isError(), (string) $result->error?->message);
            $this->drainDelayedWork();
            $this->assertNoEffect();

            $result = ($this->syncTool)($valid, false);
            static::assertFalse($result->isError(), (string) $result->error?->message);
            $this->drainDelayedWork();
            static::assertSame(1, $this->writtenEvents);
            static::assertSame(2, $this->getRequestCount(), 'one written event for the batch, delivered to the app webhook and the webhook of the user');
        });
    }

    public function testDryRunScopeIsClosedAfterAFailedDryRun(): void
    {
        $batch = new BatchTool($this->connection, static::getContainer()->get('product.repository'), $this->context);

        try {
            $batch->dryRun([['id' => Uuid::randomHex(), 'name' => 'invalid']]);
            static::fail('the invalid record fails the dry-run');
        } catch (WriteException) {
        }

        static::assertFalse(DryRunScope::isActive());
        static::assertFalse($this->context->hasState(Context::DRY_RUN));
        static::assertFalse($this->context->hasState(Context::SKIP_TRIGGER_FLOW));
    }

    /**
     * A message of the container's bus, routed to the database transport. The dispatch happens inside the scope but
     * without a rollback, so only the middleware can keep the row out of the table.
     */
    public function testMiddlewareIsWiredIntoTheMessageBusOfTheContainer(): void
    {
        $bus = static::getContainer()->get('messenger.default_bus');
        static::assertInstanceOf(MessageBusInterface::class, $bus);

        $before = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM messenger_messages');

        DryRunScope::run($this->context, static function () use ($bus): void {
            $bus->dispatch(new ContainerAsyncMessage());
        });

        static::assertSame($before, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM messenger_messages'));

        $bus->dispatch(new ContainerAsyncMessage());

        static::assertSame($before + 1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM messenger_messages'), 'outside of a dry-run the same message is queued');
    }

    private function assertNoEffect(): void
    {
        static::assertSame(0, $this->writtenEvents, 'no written event reaches a listener');
        static::assertSame(0, $this->successCallbacks, 'no success callback of the write runs');
        static::assertSame(0, $this->cacheInvalidations, 'no cache invalidation');
        static::assertSame([], $this->nonTransactionalTransport->getSent(), 'no message stays on a transport outside of the database');
        static::assertSame(0, $this->getRequestCount(), 'no webhook is sent');
        static::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM webhook_event_log'), 'no webhook is waiting in the outbox');
        static::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM webhook_delivery'), 'no webhook delivery is waiting');
        static::assertSame(0, $this->sentMails, 'no mail is sent');
        static::assertSame(0, $this->queuedMessages, 'no message was waiting in the database queue for the worker');
    }

    private function resetEffects(): void
    {
        $this->writtenEvents = 0;
        $this->successCallbacks = 0;
        $this->cacheInvalidations = 0;
        $this->preWriteMessages = 0;
        $this->sentMails = 0;
        $this->queuedMessages = 0;
        $this->nonTransactionalTransport->reset();
        $this->resetHistory();
        $this->queueWebhookResponses();
        $this->connection->executeStatement('DELETE FROM webhook_event_log');
        $this->clearQueue();
    }

    /**
     * What happens after the request: the worker consumes the queue and the webhook outbox is processed.
     */
    private function drainDelayedWork(): void
    {
        $this->queuedMessages = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM messenger_messages');
        $this->runWorker();
    }

    /**
     * @param \Closure(): void $test
     */
    private function withRework(bool $rework, \Closure $test): void
    {
        $this->queueWebhookResponses();

        $run = function () use ($test): void {
            static::getContainer()->get(WebhookManager::class)->clearInternalWebhookCache();
            $test();
        };

        $rework ? Feature::withFeatureEnabled('WEBHOOKS_REWORK', $run) : Feature::withFeatureDisabled('WEBHOOKS_REWORK', $run);
    }

    private function queueWebhookResponses(): void
    {
        for ($i = 0; $i < 4; ++$i) {
            $this->appendNewResponse(new Response(200));
        }
    }

    private function listen(string $eventName, callable $listener): void
    {
        $this->eventDispatcher->on($eventName, $listener);
    }

    /**
     * @return array<string, mixed>
     */
    private function product(): array
    {
        $id = Uuid::randomHex();

        return [
            'id' => $id,
            'productNumber' => 'dry-run-' . $id,
            'name' => 'Dry-run product',
            'stock' => 1,
            'taxId' => $this->getValidTaxId(),
            'price' => [['currencyId' => Defaults::CURRENCY, 'gross' => 10, 'net' => 8, 'linked' => false]],
        ];
    }

    /**
     * @param array<mixed> $payload
     */
    private function encode(array $payload): string
    {
        return json_encode($payload, \JSON_THROW_ON_ERROR);
    }

    /**
     * An app webhook and a webhook of a user, which has no app, for written and for deleted products.
     */
    private function createWebhooks(): void
    {
        $unique = Uuid::randomHex();
        $aclRoleId = Uuid::randomBytes();
        $integrationId = Uuid::randomBytes();
        $appId = Uuid::randomBytes();
        $now = (new \DateTime())->format(Defaults::STORAGE_DATE_TIME_FORMAT);

        $this->connection->insert('acl_role', [
            'id' => $aclRoleId,
            'name' => 'role-' . $unique,
            'privileges' => json_encode(['product:read'], \JSON_THROW_ON_ERROR),
            'created_at' => $now,
        ]);
        $this->connection->insert('integration', [
            'id' => $integrationId,
            'access_key' => 'key-' . $unique,
            'secret_access_key' => 'secret-' . $unique,
            'label' => 'integration-' . $unique,
            'created_at' => $now,
        ]);
        $this->connection->insert('app', [
            'id' => $appId,
            'name' => 'app-' . $unique,
            'path' => '/dev/null',
            'version' => '1.0.0',
            'active' => 1,
            'app_secret' => 'app-secret-' . $unique,
            'integration_id' => $integrationId,
            'acl_role_id' => $aclRoleId,
            'created_at' => $now,
        ]);

        $adminId = $this->connection->fetchOne('SELECT LOWER(HEX(id)) FROM user WHERE username = :username', ['username' => 'admin']);
        static::assertIsString($adminId);

        foreach (['product.written', 'product.deleted'] as $eventName) {
            WebhookBuilder::ofApp(Uuid::fromBytesToHex($appId))
                ->id(Uuid::randomHex())
                ->subscribe($eventName, 'https://example.com/app-hook')
                ->name('app-hook-' . $eventName)
                ->insert($this->connection);

            WebhookBuilder::ownedByUser($adminId)
                ->id(Uuid::randomHex())
                ->subscribe($eventName, 'https://example.com/user-hook')
                ->name('user-hook-' . $eventName)
                ->insert($this->connection);
        }
    }
}

/**
 * Writes record by record like the Sync tool does for a whole batch.
 *
 * @internal
 */
class BatchTool extends McpToolResponse
{
    /**
     * @param EntityRepository<*> $repository
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly EntityRepository $repository,
        private readonly Context $context,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $records
     */
    public function dryRun(array $records): McpToolResult
    {
        try {
            return $this->executeWithDryRunResult($this->connection, $this->context, function () use ($records): McpToolResult {
                $this->write($records);

                return $this->successResult(['records' => \count($records)], ['dryRun' => true]);
            });
        } catch (\Throwable $e) {
            // The failure is rethrown after the rollback, McpToolResultReferenceHandler makes the coded error of it on a server.
            return $this->errorResult($e->getMessage());
        }
    }

    /**
     * @param list<array<string, mixed>> $records
     */
    public function write(array $records): void
    {
        foreach ($records as $record) {
            $this->repository->upsert([$record], $this->context);
        }
    }
}

/**
 * @internal
 */
class NonTransactionalMessage
{
}

/**
 * @internal
 */
class ContainerAsyncMessage implements AsyncMessageInterface
{
    public string $payload = 'dry-run';
}
