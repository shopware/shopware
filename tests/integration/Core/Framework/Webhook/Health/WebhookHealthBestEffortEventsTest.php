<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Webhook\Health;

use Doctrine\DBAL\Connection;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Webhook\Event\WebhookActivationTrigger;
use Shopware\Core\Framework\Webhook\Event\WebhookDegradedEvent;
use Shopware\Core\Framework\Webhook\Event\WebhookDisabledEvent;
use Shopware\Core\Framework\Webhook\Event\WebhookSuspendedEvent;
use Shopware\Core\Framework\Webhook\EventLog\WebhookEventLogDefinition;
use Shopware\Core\Framework\Webhook\Health\DisabledOrigin;
use Shopware\Core\Framework\Webhook\Health\EndpointState;
use Shopware\Core\Framework\Webhook\Health\ErrorClassification;
use Shopware\Core\Framework\Webhook\Health\HealthConfig;
use Shopware\Core\Framework\Webhook\Health\ReactivationOutcome;
use Shopware\Core\Framework\Webhook\Health\SuspensionCause;
use Shopware\Core\Framework\Webhook\Outbox\WebhookOutboxStore;
use Shopware\Core\Framework\Webhook\Service\WebhookHealthService;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Verifies that lifecycle-listener failures cannot roll back health transitions or backlog changes.
 *
 * @internal
 */
#[Package('framework')]
class WebhookHealthBestEffortEventsTest extends TestCase
{
    use IntegrationTestBehaviour;
    use WebhookHealthFixtures;

    private const DEGRADED_THRESHOLD = 5;
    private const NON_TRANSIENT_THRESHOLD = 3;

    private IdsCollection $ids;

    private Connection $connection;

    private MockClock $clock;

    private EventDispatcher $dispatcher;

    private TestHandler $logHandler;

    private WebhookHealthService $service;

    private WebhookOutboxStore $outboxStore;

    protected function fixtureNow(): string
    {
        return $this->clock->now()->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();
        $this->connection = static::getContainer()->get(Connection::class);
        $this->clock = new MockClock(new \DateTimeImmutable('2026-06-15 12:00:00.000'));
        $this->dispatcher = new EventDispatcher();
        $this->logHandler = new TestHandler();
        $this->outboxStore = new WebhookOutboxStore($this->connection, $this->clock);

        $this->service = new WebhookHealthService(
            $this->connection,
            $this->outboxStore,
            new HealthConfig([300, 600, 1200, 2400, 3600, 14400], self::DEGRADED_THRESHOLD, self::NON_TRANSIENT_THRESHOLD, 7),
            $this->clock,
            $this->dispatcher,
            new Logger('test', [$this->logHandler]),
        );
    }

    public function testAThrowingSuspendedListenerDoesNotBlockTheSuspensionOrTheBacklogHold(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 0);
        $this->seedHealth('wh', EndpointState::Healthy, cnf: self::NON_TRANSIENT_THRESHOLD - 1);
        $this->createDelivery('evt', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->createDelivery('evt-trial', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->throwOn(WebhookSuspendedEvent::class);

        $result = $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::NonTransientAuth, $this->claimRunningEntry('evt-trial'));

        static::assertSame(EndpointState::Suspended, $result);
        $this->assertState('wh', EndpointState::Suspended);
        static::assertFalse($this->fetchActive('wh'));
        $this->assertDeliveryStatus('evt', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->assertListenerFailureLoggedFor(WebhookSuspendedEvent::class);
    }

    /**
     * @param array{state: EndpointState, ctf?: int, cnf?: int, cycle?: int, due?: bool} $health
     */
    #[DataProvider('suspensionCauseProvider')]
    public function testTheSuspendedEventNamesTheReasonThatSuspended(array $health, ErrorClassification $failure, SuspensionCause $expected): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 0);
        $this->seedHealth(
            'wh',
            $health['state'],
            ctf: $health['ctf'] ?? 0,
            cnf: $health['cnf'] ?? 0,
            cycle: $health['cycle'] ?? 0,
            cooldownUntil: ($health['due'] ?? false) ? $this->clock->now()->modify('-1 minute')->format(Defaults::STORAGE_DATE_TIME_FORMAT) : null,
        );
        $this->createDelivery('evt-trial', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);
        if ($health['due'] ?? false) {
            $this->markReleasedTrial('wh', 'evt-trial');
        }
        /** @var list<WebhookSuspendedEvent> $events */
        $events = [];
        $this->dispatcher->addListener(WebhookSuspendedEvent::class, static function (WebhookSuspendedEvent $event) use (&$events): void {
            $events[] = $event;
        });

        $result = $this->service->recordFailure($this->ids->get('wh'), $failure, $this->claimRunningEntry('evt-trial'));

        static::assertSame(EndpointState::Suspended, $result);
        static::assertCount(1, $events);
        static::assertSame($expected, $events[0]->cause);
    }

    /**
     * @return iterable<string, array{array{state: EndpointState, ctf?: int, cnf?: int, cycle?: int, due?: bool}, ErrorClassification, SuspensionCause}>
     */
    public static function suspensionCauseProvider(): iterable
    {
        yield 'a 410 on a healthy webhook' => [['state' => EndpointState::Healthy], ErrorClassification::NonTransientEndpoint, SuspensionCause::Gone];
        yield 'the third 401 in a row' => [['state' => EndpointState::Healthy, 'cnf' => self::NON_TRANSIENT_THRESHOLD - 1], ErrorClassification::NonTransientAuth, SuspensionCause::AuthStreak];
        yield 'a failed trial on the last step of the schedule' => [['state' => EndpointState::Degraded, 'ctf' => 5, 'cycle' => 5, 'due' => true], ErrorClassification::Transient, SuspensionCause::ScheduleExhausted];
        yield 'a first 401 on the last step of the schedule' => [['state' => EndpointState::Degraded, 'ctf' => 5, 'cycle' => 5, 'due' => true], ErrorClassification::NonTransientAuth, SuspensionCause::ScheduleExhausted];
    }

    public function testAThrowingDegradedListenerDoesNotBlockTheDegradeOrTheBacklogHold(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 0);
        $this->seedHealth('wh', EndpointState::Healthy, ctf: self::DEGRADED_THRESHOLD - 1);
        $this->createDelivery('evt', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->createDelivery('evt-trial', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->throwOn(WebhookDegradedEvent::class);

        $result = $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::Transient, $this->claimRunningEntry('evt-trial'));

        static::assertSame(EndpointState::Degraded, $result);
        $this->assertState('wh', EndpointState::Degraded);
        static::assertTrue($this->fetchActive('wh'));
        $this->assertDeliveryStatus('evt', WebhookEventLogDefinition::STATUS_PAUSED);
        $this->assertListenerFailureLoggedFor(WebhookDegradedEvent::class);
    }

    public function testAThrowingDisabledListenerDoesNotBlockTheOperatorKillOrTheBacklogDrop(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 0);
        $this->seedHealth('wh', EndpointState::Healthy);
        $this->createDelivery('evt', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->throwOn(WebhookDisabledEvent::class);

        $killed = $this->service->disableByOperator($this->ids->get('wh'));

        static::assertTrue($killed);
        $this->assertState('wh', EndpointState::Disabled);
        static::assertFalse($this->fetchActive('wh'));
        $this->assertDeliveryDeleted('evt');
        $this->assertListenerFailureLoggedFor(WebhookDisabledEvent::class);
    }

    public function testTheOperatorTakingOverAnAutomaticDisableIsLoggedOnce(): void
    {
        $this->seedWebhook('wh', active: false, errorCount: 0);
        $this->seedHealth('wh', EndpointState::Disabled, disabledSince: $this->fixtureNow(), disabledOrigin: DisabledOrigin::Escalation);

        $first = $this->service->disableByOperator($this->ids->get('wh'));
        $second = $this->service->disableByOperator($this->ids->get('wh'));

        static::assertFalse($first, 'the webhook was already off');
        static::assertFalse($second);
        static::assertSame(DisabledOrigin::Operator->value, $this->fetchHealthColumn('wh', 'disabled_origin'));
        static::assertCount(1, array_filter(
            $this->logHandler->getRecords(),
            fn ($record): bool => $record->message === 'Webhook endpoint disabled by operator' && ($record->context['webhookId'] ?? null) === $this->ids->get('wh')
        ));
    }

    public function testDisablingAWebhookThatNoLongerExistsReportsThat(): void
    {
        static::assertNull($this->service->disableByOperator($this->ids->get('gone')));
    }

    /**
     * @param array{state: EndpointState, origin?: DisabledOrigin}|null $health null for a webhook that no longer exists
     */
    #[DataProvider('reactivationOutcomeProvider')]
    public function testReactivationReportsWhatItDidUnderTheLock(?array $health, WebhookActivationTrigger $trigger, ReactivationOutcome $expected): void
    {
        if ($health !== null) {
            $this->seedWebhook('wh', active: \in_array($health['state'], [EndpointState::Healthy, EndpointState::Degraded], true), errorCount: 0);
            $this->seedHealth(
                'wh',
                $health['state'],
                suspendedSince: $health['state'] === EndpointState::Suspended ? $this->fixtureNow() : null,
                disabledSince: $health['state'] === EndpointState::Disabled ? $this->fixtureNow() : null,
                disabledOrigin: $health['origin'] ?? null,
            );
        }

        static::assertSame($expected, $this->service->reactivate($this->ids->get('wh'), $trigger));
    }

    /**
     * @return iterable<string, array{array{state: EndpointState, origin?: DisabledOrigin}|null, WebhookActivationTrigger, ReactivationOutcome}>
     */
    public static function reactivationOutcomeProvider(): iterable
    {
        yield 'an app resets its suspended webhook' => [['state' => EndpointState::Suspended], WebhookActivationTrigger::AppReactivateApi, ReactivationOutcome::Reactivated];
        yield 'an app resets a webhook that is healthy' => [['state' => EndpointState::Healthy], WebhookActivationTrigger::AppReactivateApi, ReactivationOutcome::Unchanged];
        yield 'an app resets a webhook the operator switched off' => [['state' => EndpointState::Disabled, 'origin' => DisabledOrigin::Operator], WebhookActivationTrigger::AppReactivateApi, ReactivationOutcome::RefusedOperatorDisabled];
        yield 'an app update meets a webhook the operator switched off' => [['state' => EndpointState::Disabled, 'origin' => DisabledOrigin::Operator], WebhookActivationTrigger::AppReset, ReactivationOutcome::RefusedOperatorDisabled];
        yield 'the operator switches their own disable back on' => [['state' => EndpointState::Disabled, 'origin' => DisabledOrigin::Operator], WebhookActivationTrigger::Manual, ReactivationOutcome::Reactivated];
        yield 'the manual switch on a degraded webhook' => [['state' => EndpointState::Degraded], WebhookActivationTrigger::Manual, ReactivationOutcome::Unchanged];
        yield 'a webhook that no longer exists' => [null, WebhookActivationTrigger::AppReactivateApi, ReactivationOutcome::Unchanged];
    }

    /**
     * @param class-string $eventClass
     */
    private function throwOn(string $eventClass): void
    {
        $this->dispatcher->addListener($eventClass, static function () use ($eventClass): void {
            throw new \RuntimeException('listener for ' . $eventClass . ' blew up');
        });
    }

    /**
     * @param class-string $eventClass
     */
    private function assertListenerFailureLoggedFor(string $eventClass): void
    {
        $matching = array_filter(
            $this->logHandler->getRecords(),
            static fn ($record): bool => $record->message === 'Webhook lifecycle event listener failed'
                && ($record->context['event'] ?? null) === $eventClass
        );

        static::assertCount(1, $matching);
    }
}
