<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Webhook\Subscriber;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseHelper\TestIntegration;
use Shopware\Core\Framework\Test\TestCaseHelper\TestUser;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Webhook\Event\WebhookActivatedEvent;
use Shopware\Core\Framework\Webhook\Event\WebhookActivationTrigger;
use Shopware\Core\Framework\Webhook\Event\WebhookDisabledEvent;
use Shopware\Core\Framework\Webhook\EventLog\WebhookEventLogDefinition;
use Shopware\Core\Framework\Webhook\Health\DisabledOrigin;
use Shopware\Core\Framework\Webhook\Health\EndpointState;
use Shopware\Core\Framework\Webhook\Health\ErrorClassification;
use Shopware\Core\Framework\Webhook\Outbox\OutboxInsert;
use Shopware\Core\Framework\Webhook\Outbox\WebhookOutboxStore;
use Shopware\Core\Framework\Webhook\Service\WebhookHealthService;
use Shopware\Core\Framework\Webhook\WebhookException;
use Shopware\Core\Test\Integration\Builder\Webhook\WebhookBuilder;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Tests\Integration\Core\Framework\App\AppFixture;
use Shopware\Tests\Integration\Core\Framework\Webhook\Health\WebhookHealthFixtures;

/**
 * @internal
 */
#[Package('framework')]
class WebhookActiveFlipSubscriberTest extends TestCase
{
    use IntegrationTestBehaviour;
    use WebhookHealthFixtures;

    private const SUSPENDED_SINCE = '2026-06-01 12:00:00.000';

    private const DISABLED_SINCE = '2026-06-02 12:00:00.000';

    private Connection $connection;

    private IdsCollection $ids;

    /**
     * @var EntityRepository<EntityCollection<Entity>>
     */
    private EntityRepository $webhookRepository;

    private WebhookOutboxStore $outboxStore;

    protected function fixtureNow(): string
    {
        return self::storageTime('now');
    }

    protected function setUp(): void
    {
        $this->connection = static::getContainer()->get(Connection::class);
        $this->ids = new IdsCollection();
        $this->webhookRepository = static::getContainer()->get('webhook.repository');
        $this->outboxStore = static::getContainer()->get(WebhookOutboxStore::class);
    }

    public function testDeactivatingHealthyWebhookDisablesItWithOperatorOriginAndDropsTheBacklog(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 0);
        $this->seedHealth('wh', EndpointState::Healthy);
        $this->seedOutboxRow('evt-queued', 'wh', held: false);

        $events = $this->captureDisabledEvents();

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function (): void {
            $this->webhookRepository->update(
                [['id' => $this->ids->get('wh'), 'active' => false]],
                Context::createDefaultContext(),
            );
        });

        $health = $this->fetchHealthRow('wh');
        static::assertSame(EndpointState::Disabled->value, $health['endpoint_state']);
        static::assertSame(DisabledOrigin::Operator->value, $health['disabled_origin']);
        static::assertNotNull($health['disabled_since']);
        static::assertSame(0, $this->fetchWebhookActive('wh'));

        $this->assertBacklogRowDropped('evt-queued');

        $disabled = $events();
        static::assertCount(1, $disabled);
        static::assertSame($this->ids->get('wh'), $disabled[0]->webhookId);
        static::assertSame(EndpointState::Healthy, $disabled[0]->fromState);
        static::assertSame(DisabledOrigin::Operator, $disabled[0]->origin);
    }

    public function testDeactivatingDegradedWebhookDisablesItCancellingTheHeldBacklog(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 4);
        $this->seedHealth('wh', EndpointState::Degraded, ctf: 4, cycle: 1, cooldownUntil: self::storageTime('+4 hours'));
        $this->seedOutboxRow('evt-held', 'wh', held: true);

        $events = $this->captureDisabledEvents();

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function (): void {
            $this->webhookRepository->update(
                [['id' => $this->ids->get('wh'), 'active' => false]],
                Context::createDefaultContext(),
            );
        });

        $health = $this->fetchHealthRow('wh');
        static::assertSame(EndpointState::Disabled->value, $health['endpoint_state']);
        static::assertSame(DisabledOrigin::Operator->value, $health['disabled_origin']);
        static::assertNull($health['cooldown_until']);

        $this->assertBacklogRowDropped('evt-held');

        $disabled = $events();
        static::assertCount(1, $disabled);
        static::assertSame(EndpointState::Degraded, $disabled[0]->fromState);
        static::assertSame(DisabledOrigin::Operator, $disabled[0]->origin);
    }

    public function testDeactivatingSuspendedWebhookIsAnEchoAndChangesNothing(): void
    {
        $this->seedWebhook('wh', active: false, errorCount: 3);
        $this->seedHealth(
            'wh',
            EndpointState::Suspended,
            cnf: 3,
            cooldownUntil: self::storageTime('+4 hours'),
            suspendedSince: self::SUSPENDED_SINCE,
        );
        $this->seedOutboxRow('evt-held', 'wh', held: true);

        $events = $this->captureDisabledEvents();

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function (): void {
            $this->webhookRepository->update(
                [['id' => $this->ids->get('wh'), 'active' => false]],
                Context::createDefaultContext(),
            );
        });

        $health = $this->fetchHealthRow('wh');
        static::assertSame(EndpointState::Suspended->value, $health['endpoint_state']);
        static::assertSame(self::SUSPENDED_SINCE, $health['suspended_since']);
        static::assertNull($health['disabled_origin']);
        static::assertNull($health['disabled_since']);

        $this->assertDeliveryStatus('evt-held', WebhookEventLogDefinition::STATUS_PAUSED);
        static::assertCount(0, $events());
    }

    public function testDeactivatingEscalationDisabledWebhookKeepsTheEscalationOrigin(): void
    {
        $this->seedWebhook('wh', active: false, errorCount: 5);
        $this->seedHealth('wh', EndpointState::Disabled, ctf: 5, disabledSince: self::DISABLED_SINCE, disabledOrigin: DisabledOrigin::Escalation);

        $events = $this->captureDisabledEvents();

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function (): void {
            $this->webhookRepository->update(
                [['id' => $this->ids->get('wh'), 'active' => false]],
                Context::createDefaultContext(),
            );
        });

        $health = $this->fetchHealthRow('wh');
        static::assertSame(EndpointState::Disabled->value, $health['endpoint_state']);
        static::assertSame(
            DisabledOrigin::Escalation->value,
            $health['disabled_origin'],
        );
        static::assertSame(self::DISABLED_SINCE, $health['disabled_since']);
        static::assertCount(0, $events());
    }

    public function testDeactivatingWebhookWithNoHealthRowInsertsDisabledRow(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 0);
        static::assertFalse($this->hasHealthRow('wh'));

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function (): void {
            $this->webhookRepository->update(
                [['id' => $this->ids->get('wh'), 'active' => false]],
                Context::createDefaultContext(),
            );
        });

        $health = $this->fetchHealthRow('wh');
        static::assertSame(EndpointState::Disabled->value, $health['endpoint_state']);
        static::assertSame(DisabledOrigin::Operator->value, $health['disabled_origin']);
        static::assertNotNull($health['disabled_since']);

        // A late delivery result must not recreate a healthy row or repair the active mirror.
        $this->seedOutboxRow('evt-trial', 'wh', held: false);
        static::getContainer()->get(WebhookHealthService::class)
            ->recordFailure($this->ids->get('wh'), ErrorClassification::Transient, $this->claimRunningEntry('evt-trial'));

        static::assertSame(
            EndpointState::Disabled->value,
            (string) $this->fetchHealthRow('wh')['endpoint_state'],
        );
        static::assertSame(0, $this->fetchWebhookActive('wh'));
    }

    public function testDeactivationIsNoOpUnderFlagOff(): void
    {
        $this->seedWebhook('wh', active: true, errorCount: 0);

        $events = $this->captureDisabledEvents();

        Feature::withFeatureDisabled('WEBHOOKS_REWORK', function (): void {
            $this->webhookRepository->update(
                [['id' => $this->ids->get('wh'), 'active' => false]],
                Context::createDefaultContext(),
            );
        });

        static::assertSame(0, $this->fetchWebhookActive('wh'));
        static::assertFalse($this->hasHealthRow('wh'));
        static::assertCount(0, $events());
    }

    public function testActivatingSuspendedWebhookHealsItUnderFlagOn(): void
    {
        $this->seedWebhook('wh', active: false, errorCount: 4);
        $this->seedHealth(
            'wh',
            EndpointState::Suspended,
            ctf: 2,
            cnf: 3,
            cycle: 2,
            cooldownUntil: self::storageTime('+4 hours'),
            suspendedSince: self::SUSPENDED_SINCE,
        );
        $this->seedOutboxRow('evt-held', 'wh', held: true);

        $events = $this->captureActivatedEvents();

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function (): void {
            $this->webhookRepository->update(
                [['id' => $this->ids->get('wh'), 'active' => true]],
                Context::createDefaultContext(),
            );
        });

        $health = $this->fetchHealthRow('wh');
        static::assertSame(EndpointState::Healthy->value, $health['endpoint_state']);
        static::assertSame(0, (int) $health['consecutive_transient_failures']);
        static::assertSame(0, (int) $health['consecutive_non_transient_failures']);
        static::assertSame(0, (int) $health['degraded_cycle_count']);
        static::assertNull($health['cooldown_until']);
        static::assertNull($health['suspended_since']);

        $webhook = $this->fetchBcColumns('wh');
        static::assertSame(1, $webhook['active']);
        static::assertSame(0, $webhook['error_count']);

        $this->assertHeldRowResumed('evt-held');

        $activated = $events();
        static::assertCount(1, $activated);
        static::assertSame($this->ids->get('wh'), $activated[0]->webhookId);
        static::assertSame(EndpointState::Suspended, $activated[0]->fromState);
        static::assertSame(WebhookActivationTrigger::Manual, $activated[0]->trigger);
        static::assertSame(
            self::SUSPENDED_SINCE,
            $activated[0]->clearedSuspendedSince?->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        );
    }

    public function testActivatingOperatorDisabledWebhookRecoversIt(): void
    {
        $this->seedWebhook('wh', active: false, errorCount: 2);
        $this->seedHealth('wh', EndpointState::Disabled, ctf: 2, disabledSince: '2026-06-02 12:00:00.000', disabledOrigin: DisabledOrigin::Operator);

        $events = $this->captureActivatedEvents();

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function (): void {
            $this->webhookRepository->update(
                [['id' => $this->ids->get('wh'), 'active' => true]],
                Context::createDefaultContext(),
            );
        });

        $health = $this->fetchHealthRow('wh');
        static::assertSame(EndpointState::Healthy->value, $health['endpoint_state']);
        static::assertSame(0, (int) $health['consecutive_transient_failures']);
        static::assertNull($health['disabled_since']);
        static::assertNull($health['disabled_origin']);

        $webhook = $this->fetchBcColumns('wh');
        static::assertSame(1, $webhook['active']);
        static::assertSame(0, $webhook['error_count']);

        $activated = $events();
        static::assertCount(1, $activated);
        static::assertSame(EndpointState::Disabled, $activated[0]->fromState);
        static::assertSame(WebhookActivationTrigger::Manual, $activated[0]->trigger);
        static::assertNull($activated[0]->clearedSuspendedSince);
    }

    public function testActivatingDegradedWebhookIsAnEchoAndDoesNotResetTheBreaker(): void
    {
        $cooldown = (new \DateTimeImmutable('+4 hours'))->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $this->seedWebhook('wh', active: true, errorCount: 4);
        $this->seedHealth('wh', EndpointState::Degraded, ctf: 4, cycle: 1, cooldownUntil: $cooldown);
        $this->seedOutboxRow('held-event', 'wh', held: true);

        $events = $this->captureActivatedEvents();

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function (): void {
            $this->webhookRepository->update(
                [['id' => $this->ids->get('wh'), 'active' => true]],
                Context::createDefaultContext(),
            );
        });

        $health = $this->fetchHealthRow('wh');
        static::assertSame(EndpointState::Degraded->value, $health['endpoint_state']);
        static::assertSame(4, (int) $health['consecutive_transient_failures']);
        static::assertSame(1, (int) $health['degraded_cycle_count']);
        static::assertSame($cooldown, $health['cooldown_until']);
        $this->assertDeliveryStatus('held-event', 'paused');
        static::assertCount(0, $events());
    }

    public function testActivatingAlreadyHealthyWebhookWritesNothing(): void
    {
        $this->seedWebhook('wh', active: false, errorCount: 3);
        $this->seedHealth('wh', EndpointState::Healthy);
        $this->seedOutboxRow('evt-stranded', 'wh', held: true);

        $events = $this->captureActivatedEvents();

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function (): void {
            $this->webhookRepository->update(
                [['id' => $this->ids->get('wh'), 'active' => true]],
                Context::createDefaultContext(),
            );
        });

        static::assertCount(0, $events());
        static::assertSame(EndpointState::Healthy->value, (string) $this->fetchHealthRow('wh')['endpoint_state']);
        static::assertNull($this->fetchHealthColumn('wh', 'updated_at'), 'a reactivation that changes nothing writes nothing');

        $webhook = $this->fetchBcColumns('wh');
        static::assertSame(1, $webhook['active'], 'the operator\'s own write switched the column on');
        static::assertSame(3, $webhook['error_count'], 'a reactivation that changes nothing does not rewrite the synced columns');

        $this->assertDeliveryStatus('evt-stranded', 'paused');
    }

    public function testActivationIsNoOpUnderFlagOff(): void
    {
        $this->seedWebhook('wh', active: false, errorCount: 4);
        $this->seedHealth('wh', EndpointState::Suspended, cnf: 3, suspendedSince: self::SUSPENDED_SINCE);
        $this->seedOutboxRow('evt-held', 'wh', held: true);

        $events = $this->captureActivatedEvents();

        Feature::withFeatureDisabled('WEBHOOKS_REWORK', function (): void {
            $this->webhookRepository->update(
                [['id' => $this->ids->get('wh'), 'active' => true]],
                Context::createDefaultContext(),
            );
        });

        static::assertCount(0, $events());
        static::assertSame(
            EndpointState::Suspended->value,
            (string) $this->fetchHealthRow('wh')['endpoint_state'],
        );
        $this->assertDeliveryStatus('evt-held', WebhookEventLogDefinition::STATUS_PAUSED);
    }

    /**
     * @return \Closure(): list<WebhookDisabledEvent>
     */
    private function captureDisabledEvents(): \Closure
    {
        /** @var \ArrayObject<int, WebhookDisabledEvent> $captured */
        $captured = new \ArrayObject();
        $listener = static function (WebhookDisabledEvent $event) use ($captured): void {
            $captured->append($event);
        };
        $hooks = EventHookDispatcher::fromContainer(static::getContainer());
        $hooks->on(WebhookDisabledEvent::class, $listener);

        return static function () use ($captured, $listener, $hooks): array {
            $hooks->off(WebhookDisabledEvent::class, $listener);

            return array_values($captured->getArrayCopy());
        };
    }

    /**
     * @return \Closure(): list<WebhookActivatedEvent>
     */
    private function captureActivatedEvents(): \Closure
    {
        /** @var \ArrayObject<int, WebhookActivatedEvent> $captured */
        $captured = new \ArrayObject();
        $listener = static function (WebhookActivatedEvent $event) use ($captured): void {
            $captured->append($event);
        };
        $hooks = EventHookDispatcher::fromContainer(static::getContainer());
        $hooks->on(WebhookActivatedEvent::class, $listener);

        return static function () use ($captured, $listener, $hooks): array {
            $hooks->off(WebhookActivatedEvent::class, $listener);

            return array_values($captured->getArrayCopy());
        };
    }

    public function testAWriteThatRepeatsTheStoredValueWritesNoHealthRow(): void
    {
        $this->seedWebhook('off', active: false, errorCount: 0);
        $this->seedWebhook('on', active: true, errorCount: 0);

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function (): void {
            $this->webhookRepository->update(
                [
                    ['id' => $this->ids->get('off'), 'active' => false],
                    ['id' => $this->ids->get('on'), 'active' => true],
                ],
                Context::createDefaultContext(),
            );
        });

        static::assertFalse($this->hasHealthRow('off'), 'repeating active=false is an echo, not an off switch');
        static::assertFalse($this->hasHealthRow('on'));
        static::assertSame(0, $this->fetchWebhookActive('off'));
        static::assertSame(1, $this->fetchWebhookActive('on'));
    }

    public function testActivatingAnInactiveWebhookWithNoHealthRowSwitchesItOn(): void
    {
        $this->seedWebhook('wh', active: false, errorCount: 0);
        static::assertFalse($this->hasHealthRow('wh'));

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function (): void {
            $this->webhookRepository->update(
                [['id' => $this->ids->get('wh'), 'active' => true]],
                Context::createDefaultContext(),
            );
        });

        $health = $this->fetchHealthRow('wh');
        static::assertSame(EndpointState::Healthy->value, $health['endpoint_state'], 'the row is created as the webhook was before the write (off), then switched on');
        static::assertNull($health['disabled_since']);
        static::assertNull($health['disabled_origin']);
        static::assertSame(['active' => 1, 'error_count' => 0], $this->fetchBcColumns('wh'));
    }

    public function testDeactivatingAWebhookWhoseRowLagsBehindTheColumnIsStillTheOperatorsOffSwitch(): void
    {
        // The row says DISABLED by escalation, but the column was switched on while no tick ran.
        $this->seedWebhook('wh', active: true, errorCount: 0);
        $this->seedHealth('wh', EndpointState::Disabled, disabledSince: '2026-06-02 12:00:00.000', disabledOrigin: DisabledOrigin::Escalation);

        Feature::withFeatureEnabled('WEBHOOKS_REWORK', function (): void {
            $this->webhookRepository->update(
                [['id' => $this->ids->get('wh'), 'active' => false]],
                Context::createDefaultContext(),
            );
        });

        $health = $this->fetchHealthRow('wh');
        static::assertSame(EndpointState::Disabled->value, $health['endpoint_state']);
        static::assertSame(DisabledOrigin::Operator->value, $health['disabled_origin'], 'a real on-to-off change is intent in every state');
        static::assertSame(0, $this->fetchWebhookActive('wh'));
    }

    public function testTheOwningIntegrationCannotSwitchOnAWebhookAnOperatorSwitchedOff(): void
    {
        $integration = TestIntegration::create($this->connection, ['webhook:update']);
        $this->ids->set('wh', WebhookBuilder::ownedByIntegration($integration->getId())->subscribe('product.written', 'https://owner.example')->insert($this->connection));
        static::getContainer()->get(WebhookHealthService::class)->disableByOperator($this->ids->get('wh'));

        $refusal = $this->switchOn('wh', $this->integrationSource($integration->getId(), ['webhook:update']));

        $this->assertOperatorDisabledRefusal($refusal);
        $this->assertStillOperatorDisabled('wh');
    }

    public function testAnotherIntegrationIsRefusedAsANonOwner(): void
    {
        $owner = TestIntegration::create($this->connection, ['webhook:update']);
        $stranger = TestIntegration::create($this->connection, ['webhook:update']);
        $this->ids->set('wh', WebhookBuilder::ownedByIntegration($owner->getId())->subscribe('product.written', 'https://owner.example')->insert($this->connection));
        static::getContainer()->get(WebhookHealthService::class)->disableByOperator($this->ids->get('wh'));

        $refusal = $this->switchOn('wh', $this->integrationSource($stranger->getId(), ['webhook:update']));

        static::assertSame(WebhookException::WEBHOOK_NOT_OWNED, $refusal?->getErrorCode());
        $this->assertStillOperatorDisabled('wh');
    }

    public function testAnAdminIntegrationCannotSwitchOnAnAppWebhookAnOperatorSwitchedOff(): void
    {
        $app = (new AppFixture(static::getContainer()->get('app.repository')))->createAppFromData();
        $this->ids->set('wh', WebhookBuilder::ofApp($app->getId())->subscribe('product.written', 'https://app.example')->insert($this->connection));
        static::getContainer()->get(WebhookHealthService::class)->disableByOperator($this->ids->get('wh'));

        $source = new AdminApiSource(null, TestIntegration::createAdmin($this->connection)->getId());
        $source->setIsAdmin(true);
        $refusal = $this->switchOn('wh', $source);

        $this->assertOperatorDisabledRefusal($refusal);
        $this->assertStillOperatorDisabled('wh');
    }

    public function testAnAdminUserWhoMayMaintainPluginsSwitchesOnAWebhookAnOperatorSwitchedOff(): void
    {
        $user = TestUser::createNewTestUser($this->connection, ['webhook:update', 'system.plugin_maintain']);
        $this->ids->set('wh', WebhookBuilder::ownedByUser($user->getUserId())->subscribe('product.written', 'https://owner.example')->insert($this->connection));
        static::getContainer()->get(WebhookHealthService::class)->disableByOperator($this->ids->get('wh'));

        $source = new AdminApiSource($user->getUserId());
        $source->setPermissions(['webhook:update', 'system.plugin_maintain']);
        $refusal = $this->switchOn('wh', $source);

        static::assertNull($refusal);
        $this->assertState('wh', EndpointState::Healthy);
        static::assertNull($this->fetchHealthColumn('wh', 'disabled_origin'));
        static::assertTrue($this->fetchActive('wh'));
    }

    public function testAnAdminUserWhoMayNotMaintainPluginsCannotSwitchOnAWebhookAnOperatorSwitchedOff(): void
    {
        $user = TestUser::createNewTestUser($this->connection, ['webhook:update']);
        $this->ids->set('wh', WebhookBuilder::ownedByUser($user->getUserId())->subscribe('product.written', 'https://owner.example')->insert($this->connection));
        static::getContainer()->get(WebhookHealthService::class)->disableByOperator($this->ids->get('wh'));

        $source = new AdminApiSource($user->getUserId());
        $source->setPermissions(['webhook:update']);
        $refusal = $this->switchOn('wh', $source);

        $this->assertOperatorDisabledRefusal($refusal);
        $this->assertStillOperatorDisabled('wh');
    }

    public function testAnIntegrationStillSwitchesOnAWebhookDisabledByEscalation(): void
    {
        $integration = TestIntegration::create($this->connection, ['webhook:update']);
        $this->ids->set('wh', WebhookBuilder::ownedByIntegration($integration->getId())->subscribe('product.written', 'https://owner.example')->inactive()->insert($this->connection));
        $this->seedHealth('wh', EndpointState::Disabled, disabledSince: self::storageTime('-1 day'), disabledOrigin: DisabledOrigin::Escalation);

        $refusal = $this->switchOn('wh', $this->integrationSource($integration->getId(), ['webhook:update']));

        static::assertNull($refusal);
        $this->assertState('wh', EndpointState::Healthy);
        static::assertTrue($this->fetchActive('wh'));
    }

    /**
     * @param list<string> $permissions
     */
    private function integrationSource(string $integrationId, array $permissions): AdminApiSource
    {
        $source = new AdminApiSource(null, $integrationId);
        $source->setPermissions($permissions);

        return $source;
    }

    private function switchOn(string $key, AdminApiSource $source): ?WebhookException
    {
        try {
            Feature::withFeatureEnabled('WEBHOOKS_REWORK', function () use ($key, $source): void {
                $this->webhookRepository->update([['id' => $this->ids->get($key), 'active' => true]], new Context($source));
            });
        } catch (WriteException $e) {
            $refusals = array_values(array_filter($e->getExceptions(), static fn (\Throwable $inner): bool => $inner instanceof WebhookException));
            static::assertCount(1, $refusals, $e->getMessage());

            return $refusals[0];
        }

        return null;
    }

    private function assertOperatorDisabledRefusal(?WebhookException $refusal): void
    {
        static::assertNotNull($refusal, 'the write must be refused');
        static::assertSame(WebhookException::WEBHOOK_OPERATOR_DISABLED, $refusal->getErrorCode());
        static::assertSame(403, $refusal->getStatusCode());
    }

    private function assertStillOperatorDisabled(string $key): void
    {
        $this->assertState($key, EndpointState::Disabled);
        static::assertSame(DisabledOrigin::Operator->value, $this->fetchHealthColumn($key, 'disabled_origin'));
        static::assertFalse($this->fetchActive($key));
    }

    private function seedOutboxRow(string $eventKey, string $webhookKey, bool $held): void
    {
        $insert = new OutboxInsert(
            webhookEventId: $this->ids->get($eventKey),
            webhookId: $this->ids->get($webhookKey),
            partitionKey: Hasher::hashBinary('default', 'xxh128'),
            serializedMessage: 'serialized-payload',
        );

        $entry = $held
            ? $this->outboxStore->recordHeldOutboxEntry($insert)
            : $this->outboxStore->recordOutboxEntry($insert);
        static::assertNotNull($entry);
    }

    private function assertBacklogRowDropped(string $eventKey): void
    {
        static::assertFalse(
            $this->connection->fetchOne(
                'SELECT 1 FROM webhook_delivery WHERE webhook_event_log_id = :id',
                ['id' => $this->ids->getBytes($eventKey)],
            ),
        );

        $log = $this->connection->fetchAssociative(
            'SELECT delivery_status, failure_reason FROM webhook_event_log WHERE id = :id',
            ['id' => $this->ids->getBytes($eventKey)],
        );
        static::assertIsArray($log);
        static::assertSame(WebhookEventLogDefinition::STATUS_FAILED, $log['delivery_status']);
        static::assertSame(
            WebhookOutboxStore::DROP_REASON_DISABLED,
            $log['failure_reason'],
        );
    }

    private function assertHeldRowResumed(string $eventKey): void
    {
        $this->assertDeliveryStatus($eventKey, WebhookEventLogDefinition::STATUS_PENDING_RETRY);
        $this->assertEventLogStatus($eventKey, WebhookEventLogDefinition::STATUS_PENDING_RETRY);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchHealthRow(string $key): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT endpoint_state, consecutive_transient_failures, consecutive_non_transient_failures,
                    degraded_cycle_count, cooldown_until, suspended_since, disabled_since, disabled_origin
             FROM webhook_health WHERE webhook_id = :id',
            ['id' => $this->ids->getBytes($key)],
        );
        static::assertIsArray($row);

        return $row;
    }

    private function fetchWebhookActive(string $key): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT active FROM webhook WHERE id = :id',
            ['id' => $this->ids->getBytes($key)],
        );
    }

    private function hasHealthRow(string $key): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT 1 FROM webhook_health WHERE webhook_id = :id',
            ['id' => $this->ids->getBytes($key)],
        );
    }

    /**
     * @return array{active: int, error_count: int}
     */
    private function fetchBcColumns(string $key): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT active, error_count FROM webhook WHERE id = :id',
            ['id' => $this->ids->getBytes($key)],
        );
        static::assertIsArray($row);

        return ['active' => (int) $row['active'], 'error_count' => (int) $row['error_count']];
    }
}
