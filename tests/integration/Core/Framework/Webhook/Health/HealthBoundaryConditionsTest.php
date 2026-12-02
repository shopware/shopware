<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Webhook\Health;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Webhook\EventLog\WebhookEventLogDefinition;
use Shopware\Core\Framework\Webhook\Health\EndpointState;
use Shopware\Core\Framework\Webhook\Health\ErrorClassification;
use Shopware\Core\Framework\Webhook\Health\HealthConfig;
use Shopware\Core\Framework\Webhook\Outbox\WebhookOutboxStore;
use Shopware\Core\Framework\Webhook\Service\WebhookHealthService;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Covers the inclusive cooldown and retirement bounds and the exclusive held-row grace bound.
 *
 * @internal
 */
#[Package('framework')]
class HealthBoundaryConditionsTest extends TestCase
{
    use IntegrationTestBehaviour;
    use WebhookHealthFixtures;

    private const COOLDOWN_SCHEDULE = [300, 600, 1200, 2400, 3600, 14400];
    private const COOLDOWN_TIER_1 = 600;
    private const DEGRADED_THRESHOLD = 5;
    private const NON_TRANSIENT_THRESHOLD = 3;
    private const MAX_SUSPENDED_DAYS = 7;

    private IdsCollection $ids;

    private Connection $connection;

    private MockClock $clock;

    private WebhookHealthService $service;

    private WebhookOutboxStore $outboxStore;

    protected function fixtureNow(): string
    {
        return $this->instant('now');
    }

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();
        $this->connection = static::getContainer()->get(Connection::class);
        $this->clock = new MockClock(new \DateTimeImmutable('2026-06-15 12:00:00.000'));
        $this->outboxStore = new WebhookOutboxStore($this->connection, $this->clock);

        $this->service = new WebhookHealthService(
            $this->connection,
            $this->outboxStore,
            new HealthConfig(self::COOLDOWN_SCHEDULE, self::DEGRADED_THRESHOLD, self::NON_TRANSIENT_THRESHOLD, self::MAX_SUSPENDED_DAYS),
            $this->clock,
            new EventDispatcher(),
            new NullLogger(),
        );
    }

    public function testCooldownExactlyAtNowCountsAsElapsedAndAdvancesTheLadder(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: self::DEGRADED_THRESHOLD);
        $this->seedHealth('wh', EndpointState::Degraded, ctf: self::DEGRADED_THRESHOLD, cycle: 0, cooldownUntil: $this->instant('now'));
        $this->createDelivery('evt-trial', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);
        $this->markReleasedTrial('wh', 'evt-trial');

        $result = $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::Transient, $this->claimRunningEntry('evt-trial'));

        static::assertSame(EndpointState::Degraded, $result);
        static::assertSame(1, $this->fetchCycle('wh'));
        static::assertSame(
            $this->instant(\sprintf('+%d seconds', self::COOLDOWN_TIER_1)),
            $this->fetchHealthColumn('wh', 'cooldown_until'),
        );
    }

    public function testCooldownOneMillisecondInTheFutureIsAStragglerAndDoesNotAdvance(): void
    {
        $cooldown = $this->instant('+1 millisecond');
        $this->seedWebhook('wh', active: true, errorCount: self::DEGRADED_THRESHOLD);
        $this->seedHealth('wh', EndpointState::Degraded, ctf: self::DEGRADED_THRESHOLD, cycle: 0, cooldownUntil: $cooldown);
        $this->createDelivery('evt-trial', 'wh', WebhookEventLogDefinition::STATUS_QUEUED);

        $result = $this->service->recordFailure($this->ids->get('wh'), ErrorClassification::Transient, $this->claimRunningEntry('evt-trial'));

        static::assertSame(EndpointState::Degraded, $result);
        static::assertSame(0, $this->fetchCycle('wh'));
        static::assertSame($cooldown, $this->fetchHealthColumn('wh', 'cooldown_until'));
    }

    public function testSuspensionExactlyAtTheSevenDayBoundRetires(): void
    {
        $this->seedWebhook('wh', active: false, errorCount: self::NON_TRANSIENT_THRESHOLD);
        $this->seedHealth(
            'wh',
            EndpointState::Suspended,
            cnf: self::NON_TRANSIENT_THRESHOLD,
            cooldownUntil: $this->instant('+1 hour'),
            suspendedSince: $this->instant(\sprintf('-%d days', self::MAX_SUSPENDED_DAYS)),
        );

        $this->service->tick();

        $this->assertState('wh', EndpointState::Disabled);
        static::assertNotNull($this->fetchHealthColumn('wh', 'disabled_since'));
    }

    public function testSuspensionOneMillisecondInsideTheBoundSurvives(): void
    {
        $this->seedWebhook('wh', active: false, errorCount: self::NON_TRANSIENT_THRESHOLD);
        $this->seedHealth(
            'wh',
            EndpointState::Suspended,
            cnf: self::NON_TRANSIENT_THRESHOLD,
            cooldownUntil: $this->instant('+1 hour'),
            suspendedSince: $this->instant(\sprintf('-%d days +1 millisecond', self::MAX_SUSPENDED_DAYS)),
        );

        $this->service->tick();

        $this->assertState('wh', EndpointState::Suspended);
        static::assertNull($this->fetchHealthColumn('wh', 'disabled_since'));
    }

    public function testHeldRowExactlyAtTheGraceAgeSurvivesTheResume(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: self::DEGRADED_THRESHOLD);
        $this->seedHealth('wh', EndpointState::Degraded, ctf: self::DEGRADED_THRESHOLD, cooldownUntil: $this->instant('+1 hour'));
        $this->createDelivery('evt', 'wh', WebhookEventLogDefinition::STATUS_PAUSED, createdAt: $this->instant(\sprintf('-%d hours', WebhookOutboxStore::HELD_GRACE_AGE_HOURS)));

        $this->service->recordSuccess($this->ids->get('wh'));

        $this->assertState('wh', EndpointState::Healthy);
        $this->assertDeliveryStatus('evt', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertEventLogStatus('evt', WebhookEventLogDefinition::STATUS_PENDING_RETRY);
    }

    public function testHeldRowOneMillisecondPastTheGraceAgeIsCancelledOnResume(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: self::DEGRADED_THRESHOLD);
        $this->seedHealth('wh', EndpointState::Degraded, ctf: self::DEGRADED_THRESHOLD, cooldownUntil: $this->instant('+1 hour'));
        $this->createDelivery('evt', 'wh', WebhookEventLogDefinition::STATUS_PAUSED, createdAt: $this->instant(\sprintf('-%d hours -1 millisecond', WebhookOutboxStore::HELD_GRACE_AGE_HOURS)));

        $this->service->recordSuccess($this->ids->get('wh'));

        $this->assertState('wh', EndpointState::Healthy);
        $this->assertDeliveryDeleted('evt');
        $this->assertEventLogStatus('evt', WebhookEventLogDefinition::STATUS_FAILED);
        $this->assertFailureReason('evt', WebhookOutboxStore::CANCEL_REASON_HELD_EXPIRED);
    }

    private function instant(string $modifier): string
    {
        return $this->clock->now()->modify($modifier)->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }
}
