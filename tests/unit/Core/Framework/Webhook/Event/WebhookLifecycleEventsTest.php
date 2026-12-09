<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Webhook\Event;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Flow\Dispatching\StorableFlow;
use Shopware\Core\Content\Flow\Dispatching\Storer\ScalarValuesStorer;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Event\FlowEventAware;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Webhook\AclPrivilegeCollection;
use Shopware\Core\Framework\Webhook\Event\WebhookActivatedEvent;
use Shopware\Core\Framework\Webhook\Event\WebhookActivationTrigger;
use Shopware\Core\Framework\Webhook\Event\WebhookDegradedEvent;
use Shopware\Core\Framework\Webhook\Event\WebhookDisabledEvent;
use Shopware\Core\Framework\Webhook\Event\WebhookHealthEventBehaviour;
use Shopware\Core\Framework\Webhook\Event\WebhookSuspendedEvent;
use Shopware\Core\Framework\Webhook\Health\DisabledOrigin;
use Shopware\Core\Framework\Webhook\Health\EndpointState;
use Shopware\Core\Framework\Webhook\Health\SuspensionCause;
use Shopware\Core\Framework\Webhook\Hookable;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(WebhookSuspendedEvent::class)]
#[CoversTrait(WebhookHealthEventBehaviour::class)]
class WebhookLifecycleEventsTest extends TestCase
{
    public function testPayloadsCarryIdsNamesStateAndTimesOnlyNeverTheUrl(): void
    {
        $since = new \DateTimeImmutable('2026-06-01 12:00:00');
        $occurredAt = new \DateTimeImmutable('2026-06-02 08:30:00');
        $event = new WebhookSuspendedEvent('wh-id', 'app-id', EndpointState::Healthy, $since, SuspensionCause::AuthStreak, 'order-sync', 'checkout.order.placed', $occurredAt);

        $payload = $event->getWebhookPayload();

        static::assertSame('wh-id', $payload['webhookId']);
        static::assertSame('order-sync', $payload['webhookName']);
        static::assertSame('checkout.order.placed', $payload['eventName']);
        static::assertSame($occurredAt->format(\DateTimeInterface::ATOM), $payload['occurredAt']);
        static::assertArrayNotHasKey('url', $payload);
        foreach ($payload as $value) {
            static::assertTrue($value === null || \is_string($value));
        }

        static::assertSame($since->format(\DateTimeInterface::ATOM), $payload['suspendedSince']);
        static::assertSame('auth_streak', $payload['cause']);
    }

    /**
     * @param list<string> $expectedFields
     */
    #[DataProvider('fieldOrderProvider')]
    public function testSchemaAndPayloadListTheFieldsInOneFixedOrder(Hookable&FlowEventAware $event, array $expectedFields): void
    {
        $schema = $event::getAvailableData()->toArray();

        static::assertSame(array_fill_keys($expectedFields, ['type' => 'string']), $schema);
        static::assertSame($expectedFields, array_keys($event->getWebhookPayload()));
    }

    /**
     * @return iterable<string, array{Hookable&FlowEventAware, list<string>}>
     */
    public static function fieldOrderProvider(): iterable
    {
        $at = new \DateTimeImmutable('2026-06-02T08:30:00+00:00');

        yield 'activated puts trigger and clearedSuspendedSince after fromState' => [
            new WebhookActivatedEvent('wh-id', 'app-id', EndpointState::Degraded, WebhookActivationTrigger::Trial, 'order-sync', 'checkout.order.placed', $at, $at),
            ['webhookId', 'fromState', 'trigger', 'clearedSuspendedSince', 'webhookName', 'eventName', 'occurredAt'],
        ];
        yield 'degraded has the common fields only' => [
            new WebhookDegradedEvent('wh-id', 'app-id', EndpointState::Healthy, 'order-sync', 'checkout.order.placed', $at),
            ['webhookId', 'fromState', 'webhookName', 'eventName', 'occurredAt'],
        ];
        yield 'suspended puts suspendedSince and cause after fromState' => [
            new WebhookSuspendedEvent('wh-id', 'app-id', EndpointState::Degraded, $at, SuspensionCause::AuthStreak, 'order-sync', 'checkout.order.placed', $at),
            ['webhookId', 'fromState', 'suspendedSince', 'cause', 'webhookName', 'eventName', 'occurredAt'],
        ];
        yield 'disabled puts origin after fromState' => [
            new WebhookDisabledEvent('wh-id', 'app-id', EndpointState::Suspended, DisabledOrigin::Escalation, 'order-sync', 'checkout.order.placed', $at),
            ['webhookId', 'fromState', 'origin', 'webhookName', 'eventName', 'occurredAt'],
        ];
    }

    /**
     * @param list<string> $expectedFields
     */
    #[DataProvider('flowValuesProvider')]
    public function testAFlowRestoredFromTheStoredValuesReadsThePayloadFields(Hookable&FlowEventAware $event, array $expectedFields): void
    {
        $storer = new ScalarValuesStorer();
        $flow = new StorableFlow($event->getName(), Context::createDefaultContext(), $storer->store($event, []));

        $storer->restore($flow);

        static::assertSame($event->getWebhookPayload(), $flow->data());
        static::assertSame($expectedFields, array_keys($flow->data()));
    }

    /**
     * @return iterable<string, array{Hookable&FlowEventAware, list<string>}>
     */
    public static function flowValuesProvider(): iterable
    {
        yield from self::fieldOrderProvider();
        yield 'degraded keeps an unknown webhook and event name as null' => [
            new WebhookDegradedEvent('wh-id', 'app-id', EndpointState::Healthy, null, null, new \DateTimeImmutable('2026-06-02T08:30:00+00:00')),
            ['webhookId', 'fromState', 'webhookName', 'eventName', 'occurredAt'],
        ];
    }

    public function testOnlyTheOwningAppMaySeeItsEndpointsHealth(): void
    {
        $event = $this->suspendedEvent('wh-id', 'owner-app');
        $permissions = new AclPrivilegeCollection([]);

        static::assertTrue($event->isAllowed('owner-app', $permissions));
        static::assertFalse($event->isAllowed('another-app', $permissions));
        static::assertFalse($this->suspendedEvent('wh-id', null)->isAllowed('any-app', $permissions));
    }

    public function testSharedDataContract(): void
    {
        $event = $this->suspendedEvent('wh-id', 'owner-app');

        static::assertSame('wh-id', $event->getWebhookId());
        static::assertSame(EndpointState::Healthy->value, $event->getFromState());
        static::assertSame('order-sync', $event->getWebhookName());
        static::assertSame('checkout.order.placed', $event->getEventName());
        static::assertSame('2026-06-01T12:00:00+00:00', $event->getOccurredAt());
        static::assertInstanceOf(SystemSource::class, $event->getContext()->getSource());
    }

    private function suspendedEvent(string $webhookId, ?string $appId): WebhookSuspendedEvent
    {
        return new WebhookSuspendedEvent(
            $webhookId,
            $appId,
            EndpointState::Healthy,
            new \DateTimeImmutable('2026-06-01T12:00:00+00:00'),
            SuspensionCause::AuthStreak,
            'order-sync',
            'checkout.order.placed',
            new \DateTimeImmutable('2026-06-01T12:00:00+00:00'),
        );
    }
}
