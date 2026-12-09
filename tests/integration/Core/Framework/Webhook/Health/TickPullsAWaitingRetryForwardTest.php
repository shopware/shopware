<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Webhook\Health;

use Doctrine\DBAL\Connection;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\App\Payload\AppPayloadServiceHelper;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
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
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\Stub\MessageBus\CollectingMessageBus;
use Symfony\Component\Clock\MockClock;

/**
 * A deliverable row whose retry is not due yet, while nothing else is in flight, becomes the trial once the wait is over.
 *
 * @internal
 */
#[Package('framework')]
class TickPullsAWaitingRetryForwardTest extends TestCase
{
    use IntegrationTestBehaviour;
    use WebhookHealthFixtures;

    private const DEGRADED_THRESHOLD = 5;

    private Connection $connection;

    private IdsCollection $ids;

    private MockClock $clock;

    private WebhookOutboxStore $outboxStore;

    private ?\Closure $onMarkPendingRetry = null;

    private WebhookHealthService $service;

    private MockHandler $http;

    private WebhookDeliveryService $delivery;

    protected function fixtureNow(): string
    {
        return $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();
        $this->connection = static::getContainer()->get(Connection::class);
        $this->clock = new MockClock(new \DateTimeImmutable());

        $beforeMarkPendingRetry = function (OutboxEntry $entry): void {
            if ($this->onMarkPendingRetry !== null) {
                ($this->onMarkPendingRetry)($entry);
            }
        };
        $this->outboxStore = new class($this->connection, $this->clock, $beforeMarkPendingRetry) extends WebhookOutboxStore {
            /**
             * @param \Closure(OutboxEntry): void $beforeMarkPendingRetry
             */
            public function __construct(Connection $connection, ClockInterface $clock, private readonly \Closure $beforeMarkPendingRetry)
            {
                parent::__construct($connection, $clock);
            }

            public function markPendingRetry(OutboxEntry $entry, \DateTimeImmutable $retryAt, ?DeliveryResponse $response): bool
            {
                ($this->beforeMarkPendingRetry)($entry);

                return parent::markPendingRetry($entry, $retryAt, $response);
            }
        };

        $this->service = new WebhookHealthService(
            $this->connection,
            $this->outboxStore,
            new HealthConfig([300, 600, 1200, 2400, 3600, 14400], self::DEGRADED_THRESHOLD, 3, 7),
            $this->clock,
            static::getContainer()->get('event_dispatcher'),
            new NullLogger(),
        );

        $this->http = new MockHandler();
        $this->delivery = new WebhookDeliveryService(
            new WebhookClient(new Client(['handler' => HandlerStack::create($this->http)]), $this->clock),
            static::getContainer()->get(AppPayloadServiceHelper::class),
            static::getContainer()->get(WebhookSigningSecretResolver::class),
            $this->outboxStore,
            new RetryDelayCalculator($this->clock),
            new CollectingMessageBus(),
            $this->service,
            new NullLogger(),
            false,
        );
    }

    public function testAFailureDecidedWhileHealthyLeavesAWaitingRetryThatTheNextTickPullsForward(): void
    {
        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function (): void {
            $this->seedWebhook('wh');
            $this->seedHealth('wh', EndpointState::Healthy, ctf: self::DEGRADED_THRESHOLD - 2);
            $this->createDelivery('evt-x', 'wh', WebhookEventLogDefinition::STATUS_QUEUED, previousAttempts: 4);
            $this->createDelivery('evt-y', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);
            $this->http->append(new Response(503), new Response(503));

            $xSequence = $this->fetchDeliveryId('evt-x');
            $stateWhenYRan = null;
            $this->onMarkPendingRetry = function (OutboxEntry $entry) use ($xSequence, &$stateWhenYRan): void {
                if ($entry->sequence !== $xSequence) {
                    return;
                }
                $this->onMarkPendingRetry = null;
                $stateWhenYRan = $this->fetchHealthColumn('wh', 'endpoint_state');
                $this->delivery->deliver($this->message('evt-y', 'wh'));
            };

            $this->delivery->deliver($this->message('evt-x', 'wh'));
            $this->onMarkPendingRetry = null;

            static::assertSame(EndpointState::Healthy->value, $stateWhenYRan, 'X was decided while the webhook was HEALTHY');
            $this->assertState('wh', EndpointState::Degraded);
            $this->assertDeliveryStatus('evt-x', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
            $this->assertDeliveryStatus('evt-y', WebhookEventLogDefinition::STATUS_PAUSED);
            static::assertGreaterThan($this->at('+10 minutes'), $this->fetchNextRetryAt('evt-x'), 'X waits for its retry');

            $this->clock->modify('+10 minutes');
            $this->service->tick();

            static::assertSame($this->fixtureNow(), $this->fetchNextRetryAt('evt-x'));
            static::assertSame($xSequence, $this->fetchTrialDeliveryId('wh'));
            $this->assertDeliveryStatus('evt-y', WebhookEventLogDefinition::STATUS_PAUSED);
        });
    }

    public function testAPulledForwardTrialThatFailsIsHeldAgainAndTheScheduleClimbsOneStep(): void
    {
        $this->seedWaitingRetryOnADegradedWebhook();
        $this->service->tick();
        static::assertSame($this->fetchDeliveryId('evt-far'), $this->fetchTrialDeliveryId('wh'));

        $this->http->append(new Response(503));
        Feature::withFeatureEnabled('WEBHOOKS_REWORK', fn () => $this->delivery->deliver($this->message('evt-far', 'wh')));

        $this->assertState('wh', EndpointState::Degraded);
        $this->assertDeliveryStatus('evt-far', WebhookEventLogDefinition::STATUS_PAUSED);
        static::assertSame(1, $this->fetchCycle('wh'));
        static::assertSame($this->at('+600 seconds'), $this->fetchHealthColumn('wh', 'cooldown_until'));
        $this->assertDeliveryStatus('evt-held', WebhookEventLogDefinition::STATUS_PAUSED);
    }

    public function testAPulledForwardTrialThatSucceedsClimbsOneState(): void
    {
        $this->seedWaitingRetryOnADegradedWebhook();
        $this->service->tick();
        static::assertSame($this->fetchDeliveryId('evt-far'), $this->fetchTrialDeliveryId('wh'));

        $this->http->append(new Response(200));
        Feature::withFeatureEnabled('WEBHOOKS_REWORK', fn () => $this->delivery->deliver($this->message('evt-far', 'wh')));

        $this->assertState('wh', EndpointState::Healthy);
        $this->assertEventLogStatus('evt-far', WebhookEventLogDefinition::STATUS_SUCCESS);
        $this->assertDeliveryStatus('evt-held', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
    }

    private function seedWaitingRetryOnADegradedWebhook(): void
    {
        $this->seedWebhook('wh');
        $this->seedHealth('wh', EndpointState::Degraded, ctf: self::DEGRADED_THRESHOLD, cooldownUntil: $this->at('-1 hour'));
        $this->createDelivery('evt-far', 'wh', WebhookEventLogDefinition::STATUS_PENDING_RETRY, previousAttempts: 1);
        $this->setNextRetryAt('evt-far', $this->at('+4 hours'));
        $this->createDelivery('evt-held', 'wh', WebhookEventLogDefinition::STATUS_PAUSED);
    }

    private function at(string $modifier): string
    {
        return $this->clock->now()->modify($modifier)->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }

    private function message(string $eventKey, string $webhookKey): WebhookEventMessage
    {
        return new WebhookEventMessage(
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
    }
}
