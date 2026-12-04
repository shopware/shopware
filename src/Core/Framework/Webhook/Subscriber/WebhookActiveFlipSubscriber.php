<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Webhook\Subscriber;

use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWriteEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Webhook\Event\WebhookActivationTrigger;
use Shopware\Core\Framework\Webhook\Service\WebhookHealthService;
use Shopware\Core\Framework\Webhook\WebhookDefinition;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * A write that changes `active` carries operator intent in either direction; a write that repeats the stored value carries none.
 *
 * @internal
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\Webhook\Subscriber\WebhookActiveFlipSubscriberTest
 */
#[Package('framework')]
class WebhookActiveFlipSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly WebhookHealthService $healthService,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            EntityWriteEvent::class => 'requestActiveChangeSet',
            WebhookDefinition::ENTITY_NAME . '.written' => 'onWebhookWritten',
        ];
    }

    public function requestActiveChangeSet(EntityWriteEvent $event): void
    {
        if (!Feature::isActive('WEBHOOKS_REWORK')) {
            return;
        }

        foreach ($event->getCommandsForEntity(WebhookDefinition::ENTITY_NAME) as $command) {
            if ($command instanceof UpdateCommand && $command->hasField('active')) {
                $command->requestChangeSet();
            }
        }
    }

    public function onWebhookWritten(EntityWrittenEvent $event): void
    {
        if (!Feature::isActive('WEBHOOKS_REWORK')) {
            return;
        }

        foreach ($event->getWriteResults() as $writeResult) {
            $webhookId = $writeResult->getPayload()['id'] ?? null;
            $changeSet = $writeResult->getChangeSet();
            // A write that repeats the stored value is an echo and carries no intent.
            if (!\is_string($webhookId) || $changeSet === null || !$changeSet->hasChanged('active')) {
                continue;
            }

            if ((bool) $changeSet->getAfter('active')) {
                $this->healthService->reactivate($webhookId, WebhookActivationTrigger::Manual, activeBefore: false);

                continue;
            }

            $this->healthService->disableByOperator($webhookId, activeBefore: true);
        }
    }
}
