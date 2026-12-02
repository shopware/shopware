<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Webhook\Health;

use Doctrine\DBAL\Connection;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\App\Payload\AppPayloadServiceHelper;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Webhook\Event\WebhookActivatedEvent;
use Shopware\Core\Framework\Webhook\Event\WebhookActivationTrigger;
use Shopware\Core\Framework\Webhook\Event\WebhookDegradedEvent;
use Shopware\Core\Framework\Webhook\EventLog\WebhookEventLogDefinition;
use Shopware\Core\Framework\Webhook\Health\EndpointState;
use Shopware\Core\Framework\Webhook\Health\HealthConfig;
use Shopware\Core\Framework\Webhook\Message\WebhookEventMessage;
use Shopware\Core\Framework\Webhook\Outbox\DeliveryResponse;
use Shopware\Core\Framework\Webhook\Outbox\OutboxEntry;
use Shopware\Core\Framework\Webhook\Outbox\RetryDelayCalculator;
use Shopware\Core\Framework\Webhook\Outbox\WebhookOutboxStore;
use Shopware\Core\Framework\Webhook\Service\WebhookClient;
use Shopware\Core\Framework\Webhook\Service\WebhookDeliveryService;
use Shopware\Core\Framework\Webhook\Service\WebhookHealthService;
use Shopware\Core\Framework\Webhook\Service\WebhookSigningSecretResolver;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\Stub\MessageBus\CollectingMessageBus;

/**
 * A tick that runs while a trial's success is half recorded (F07), and a worker that dies in between.
 *
 * @internal
 */
#[Package('framework')]
class SuccessWriteRaceTest extends TestCase
{
    use IntegrationTestBehaviour;
    use WebhookHealthFixtures;

    private const GAP_BEFORE_ROW_WRITE = 'before the row write';
    private const GAP_AFTER_ROW_WRITE = 'after the row write';

    private Connection $connection;

    private IdsCollection $ids;

    private WebhookOutboxStore $outboxStore;

    private WebhookHealthService $service;

    private WebhookDeliveryService $delivery;

    private ?string $tickGap = null;

    /**
     * @var list<int|null>
     */
    private array $trialMarksSeenByTheTick = [];

    protected function fixtureNow(): string
    {
        return self::storageTime('now');
    }

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();
        $this->connection = static::getContainer()->get(Connection::class);
        $clock = static::getContainer()->get(ClockInterface::class);

        $tickIn = function (string $gap): void {
            if ($this->tickGap !== $gap) {
                return;
            }
            $this->service->tick();
            $this->trialMarksSeenByTheTick[] = $this->fetchTrialDeliveryId('wh');
        };
        $this->outboxStore = new class($this->connection, $clock, $tickIn) extends WebhookOutboxStore {
            /**
             * @param \Closure(string): void $tickIn
             */
            public function __construct(Connection $connection, ClockInterface $clock, private readonly \Closure $tickIn)
            {
                parent::__construct($connection, $clock);
            }

            public function markSuccess(OutboxEntry $entry, ?DeliveryResponse $response): bool
            {
                ($this->tickIn)(SuccessWriteRaceTest::gapBeforeRowWrite());
                $written = parent::markSuccess($entry, $response);
                ($this->tickIn)(SuccessWriteRaceTest::gapAfterRowWrite());

                return $written;
            }
        };

        $this->service = new WebhookHealthService(
            $this->connection,
            $this->outboxStore,
            new HealthConfig([300, 600, 1200, 2400, 3600, 14400], 5, 3, 7),
            $clock,
            static::getContainer()->get('event_dispatcher'),
            new NullLogger(),
        );

        $guzzle = new MockHandler(array_fill(0, 3, new Response(200)));
        $this->delivery = new WebhookDeliveryService(
            new WebhookClient(new Client(['handler' => HandlerStack::create($guzzle)]), $clock),
            static::getContainer()->get(AppPayloadServiceHelper::class),
            static::getContainer()->get(WebhookSigningSecretResolver::class),
            $this->outboxStore,
            new RetryDelayCalculator($clock),
            new CollectingMessageBus(),
            $this->service,
            new NullLogger(),
            false,
        );
    }

    public static function gapBeforeRowWrite(): string
    {
        return self::GAP_BEFORE_ROW_WRITE;
    }

    public static function gapAfterRowWrite(): string
    {
        return self::GAP_AFTER_ROW_WRITE;
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function gaps(): iterable
    {
        yield self::GAP_BEFORE_ROW_WRITE => [self::GAP_BEFORE_ROW_WRITE];
        yield self::GAP_AFTER_ROW_WRITE => [self::GAP_AFTER_ROW_WRITE];
    }

    #[DataProvider('gaps')]
    public function testADegradedTrialsSuccessPromotesAsTrialWhenNothingElseIsHeld(string $gap): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 5);
        $this->seedHealth('wh', EndpointState::Degraded, cooldownUntil: self::storageTime('-1 hour'), ctf: 5);
        $this->createDelivery('evt-trial', 'wh', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->service->tick();
        static::assertSame($this->fetchDeliveryId('evt-trial'), $this->fetchTrialDeliveryId('wh'));

        $events = $this->captureLifecycleEvents();
        $this->tickGap = $gap;
        $this->deliverSuccessfully('evt-trial', 'wh');
        $this->tickGap = null;
        $this->service->tick();
        $emitted = $events();

        static::assertCount(1, $this->trialMarksSeenByTheTick, 'the tick ran in the gap');
        $this->assertState('wh', EndpointState::Healthy);
        static::assertSame(0, $this->fetchCtf('wh'));
        static::assertNull($this->fetchTrialDeliveryId('wh'));
        $this->assertDeliveryDeleted('evt-trial');
        $this->assertEventLogStatus('evt-trial', WebhookEventLogDefinition::STATUS_SUCCESS);
        static::assertCount(1, $emitted, 'one recovery, one lifecycle event');
        static::assertInstanceOf(WebhookActivatedEvent::class, $emitted[0]);
        static::assertSame(WebhookActivationTrigger::Trial, $emitted[0]->trigger, 'the trial proved the recovery, not idleness');
    }

    #[DataProvider('gaps')]
    public function testADegradedTrialsSuccessReleasesNoSecondTrialBeforeItPromotes(string $gap): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 5);
        $this->seedHealth('wh', EndpointState::Degraded, cooldownUntil: self::storageTime('-1 hour'), ctf: 5);
        $this->createDelivery('evt-trial', 'wh', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->createDelivery('evt-held', 'wh', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->service->tick();
        $trialId = $this->fetchDeliveryId('evt-trial');
        $heldId = $this->fetchDeliveryId('evt-held');
        static::assertSame($trialId, $this->fetchTrialDeliveryId('wh'));

        $events = $this->captureLifecycleEvents();
        $this->tickGap = $gap;
        $this->deliverSuccessfully('evt-trial', 'wh');
        $this->tickGap = null;
        $emitted = $events();

        static::assertCount(1, $this->trialMarksSeenByTheTick, 'the tick ran in the gap');
        static::assertNotSame($heldId, $this->trialMarksSeenByTheTick[0], 'the tick released no second trial');
        $this->assertState('wh', EndpointState::Healthy);
        static::assertNull($this->fetchTrialDeliveryId('wh'));
        $this->assertDeliveryDeleted('evt-trial');
        $this->assertEventLogStatus('evt-trial', WebhookEventLogDefinition::STATUS_SUCCESS);
        $this->assertDeliveryStatus('evt-held', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        static::assertCount(1, $emitted);
        static::assertInstanceOf(WebhookActivatedEvent::class, $emitted[0]);
        static::assertSame(WebhookActivationTrigger::Trial, $emitted[0]->trigger);
    }

    #[DataProvider('gaps')]
    public function testASuspendedTrialsSuccessReleasesNoSecondTrial(string $gap): void
    {
        $this->seedSuspendedWithATrialAndAHeldRow();

        $this->service->tick();
        $trialId = $this->fetchDeliveryId('evt-trial');
        static::assertSame($trialId, $this->fetchTrialDeliveryId('wh'));
        $this->assertDeliveryStatus('evt-held', WebhookEventLogDefinition::STATUS_PAUSED);

        $events = $this->captureLifecycleEvents();
        $this->tickGap = $gap;
        $this->deliverSuccessfully('evt-trial', 'wh');
        $this->tickGap = null;
        $this->service->tick();
        $emitted = $events();

        static::assertCount(1, $this->trialMarksSeenByTheTick, 'the tick ran in the gap');
        static::assertSame($trialId, $this->trialMarksSeenByTheTick[0], 'the tick released no second trial');
        $this->assertState('wh', EndpointState::Degraded);
        $this->assertDeliveryStatus('evt-held', WebhookEventLogDefinition::STATUS_PAUSED);
        static::assertSame($trialId, $this->fetchTrialDeliveryId('wh'), 'the trial mark did not move to a second release');
        $this->assertDeliveryDeleted('evt-trial');
        $this->assertEventLogStatus('evt-trial', WebhookEventLogDefinition::STATUS_SUCCESS);
        static::assertCount(1, $emitted);
        static::assertInstanceOf(WebhookDegradedEvent::class, $emitted[0]);
    }

    public function testAWorkerThatDiesAfterTheHealthUpdateOfADegradedTrialRedeliversItWithoutASecondEvent(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 5);
        $this->seedHealth('wh', EndpointState::Degraded, cooldownUntil: self::storageTime('-1 hour'), ctf: 5);
        $this->createDelivery('evt-trial', 'wh', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->service->tick();

        $events = $this->captureLifecycleEvents();
        $this->service->recordSuccess($this->ids->get('wh'), $this->claimRunningEntry('evt-trial'));

        $this->assertState('wh', EndpointState::Healthy);
        $this->assertDeliveryStatus('evt-trial', WebhookEventLogDefinition::STATUS_RUNNING);

        $this->outboxStore->resetRunningForPartition(Hasher::hashBinary(WebhookEventMessage::DEFAULT_PARTITION_KEY, 'xxh128'), 0);
        $this->assertDeliveryStatus('evt-trial', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertEventLogStatus('evt-trial', WebhookEventLogDefinition::STATUS_PENDING_RETRY);

        $this->deliverSuccessfully('evt-trial', 'wh');
        $emitted = $events();

        $this->assertState('wh', EndpointState::Healthy);
        $this->assertDeliveryDeleted('evt-trial');
        $this->assertEventLogStatus('evt-trial', WebhookEventLogDefinition::STATUS_SUCCESS);
        static::assertCount(1, $emitted, 'the redelivery finds a clean HEALTHY webhook and sends no second event');
        static::assertInstanceOf(WebhookActivatedEvent::class, $emitted[0]);
        static::assertSame(WebhookActivationTrigger::Trial, $emitted[0]->trigger);
    }

    public function testAWorkerThatDiesAfterTheHealthUpdateOfASuspendedTrialHoldsItAgainAsTheNextTrial(): void
    {
        $this->seedSuspendedWithATrialAndAHeldRow();
        $this->service->tick();
        $trialId = $this->fetchDeliveryId('evt-trial');

        $events = $this->captureLifecycleEvents();
        $this->service->recordSuccess($this->ids->get('wh'), $this->claimRunningEntry('evt-trial'));
        $this->assertState('wh', EndpointState::Degraded);

        $this->outboxStore->resetRunningForPartition(Hasher::hashBinary(WebhookEventMessage::DEFAULT_PARTITION_KEY, 'xxh128'), 0);
        $this->assertDeliveryStatus('evt-trial', WebhookEventLogDefinition::STATUS_PAUSED);
        static::assertSame($trialId, $this->fetchTrialDeliveryId('wh'));

        $this->service->tick();
        $this->assertDeliveryStatus('evt-trial', WebhookEventLogDefinition::STATUS_PAUSED);

        $this->connection->executeStatement(
            'UPDATE webhook_health SET cooldown_until = :past WHERE webhook_id = :id',
            ['past' => self::storageTime('-1 minute'), 'id' => $this->ids->getBytes('wh')]
        );
        $this->service->tick();
        $this->assertDeliveryStatus('evt-trial', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertDeliveryStatus('evt-held', WebhookEventLogDefinition::STATUS_PAUSED);
        static::assertSame($trialId, $this->fetchTrialDeliveryId('wh'));

        $this->deliverSuccessfully('evt-trial', 'wh');
        $emitted = $events();

        $this->assertState('wh', EndpointState::Healthy);
        $this->assertDeliveryDeleted('evt-trial');
        $this->assertDeliveryStatus('evt-held', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        static::assertCount(2, $emitted, 'one event per state entry, none repeated');
        static::assertInstanceOf(WebhookDegradedEvent::class, $emitted[0]);
        static::assertInstanceOf(WebhookActivatedEvent::class, $emitted[1]);
        static::assertSame(WebhookActivationTrigger::Trial, $emitted[1]->trigger);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function successesThatChangeNoState(): iterable
    {
        yield 'no health row' => ['no health row'];
        yield 'clean HEALTHY row' => ['clean HEALTHY row'];
        yield 'HEALTHY row with a streak' => ['HEALTHY row with a streak'];
        yield 'stale attempt' => ['stale attempt'];
    }

    #[DataProvider('successesThatChangeNoState')]
    public function testASuccessThatChangesNoStateWritesTheRowExactlyOnce(string $case): void
    {
        $this->seedWebhook('wh', active: true);
        if ($case === 'clean HEALTHY row') {
            $this->seedHealth('wh', EndpointState::Healthy);
        } elseif ($case === 'HEALTHY row with a streak') {
            $this->seedHealth('wh', EndpointState::Healthy, ctf: 2);
        } elseif ($case === 'stale attempt') {
            $this->seedHealth('wh', EndpointState::Degraded, ctf: 5, cooldownUntil: self::storageTime('+1 hour'));
        }
        $this->createDelivery('evt', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);
        $entry = $this->claimRunningEntry('evt');
        if ($case === 'stale attempt') {
            $this->outboxStore->resetRunningForPartition(Hasher::hashBinary(WebhookEventMessage::DEFAULT_PARTITION_KEY, 'xxh128'), 0);
        }

        $events = $this->captureLifecycleEvents();
        $writes = 0;
        $this->service->recordSuccess($this->ids->get('wh'), $entry, static function () use (&$writes): void {
            ++$writes;
        });
        $emitted = $events();

        static::assertSame(1, $writes, 'the row is written exactly once');
        static::assertSame([], $emitted);
        if ($case === 'stale attempt') {
            $this->assertState('wh', EndpointState::Degraded);
            static::assertSame(5, $this->fetchCtf('wh'), 'a stale attempt changes no health');
        } elseif ($case === 'HEALTHY row with a streak') {
            $this->assertState('wh', EndpointState::Healthy);
            static::assertSame(0, $this->fetchCtf('wh'), 'the success still clears the streak');
        }
    }

    private function seedSuspendedWithATrialAndAHeldRow(): void
    {
        $this->seedWebhook('wh', active: false, errorCount: 3);
        $this->seedHealth(
            'wh',
            EndpointState::Suspended,
            cnf: 3,
            cooldownUntil: self::storageTime('-1 hour'),
            suspendedSince: self::storageTime('-1 day'),
        );
        $this->createDelivery('evt-trial', 'wh', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->createDelivery('evt-held', 'wh', WebhookEventLogDefinition::STATUS_PAUSED);
    }

    private function deliverSuccessfully(string $eventKey, string $webhookKey): void
    {
        $message = new WebhookEventMessage(
            $this->ids->get($eventKey),
            ['data' => ['payload' => []]],
            null,
            $this->ids->get($webhookKey),
            '6.7.0.0',
            self::FIXTURE_URL,
            's3cr3t',
            Defaults::LANGUAGE_SYSTEM,
            'en-GB',
        );

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', fn () => $this->delivery->deliver($message));
    }

    /**
     * @return \Closure(): list<object>
     */
    private function captureLifecycleEvents(): \Closure
    {
        /** @var \ArrayObject<int, object> $captured */
        $captured = new \ArrayObject();
        $listener = static function (object $event) use ($captured): void {
            $captured->append($event);
        };
        $hooks = EventHookDispatcher::fromContainer(static::getContainer());
        $hooks->on(WebhookActivatedEvent::class, $listener);
        $hooks->on(WebhookDegradedEvent::class, $listener);

        return static function () use ($captured, $listener, $hooks): array {
            $hooks->off(WebhookActivatedEvent::class, $listener);
            $hooks->off(WebhookDegradedEvent::class, $listener);

            return array_values($captured->getArrayCopy());
        };
    }
}
