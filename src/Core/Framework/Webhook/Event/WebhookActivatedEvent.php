<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Webhook\Event;

use Shopware\Core\Content\Flow\Dispatching\Aware\ScalarValuesAware;
use Shopware\Core\Framework\Event\FlowEventAware;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Webhook\Health\EndpointState;
use Shopware\Core\Framework\Webhook\Hookable;

/**
 * @internal
 */
#[Package('framework')]
final readonly class WebhookActivatedEvent implements Hookable, FlowEventAware, ScalarValuesAware
{
    use WebhookHealthEventBehaviour;

    public const NAME = 'webhook.health.activated';

    private const DETAIL_FIELDS = ['trigger', 'clearedSuspendedSince'];

    public function __construct(
        public string $webhookId,
        public ?string $appId,
        public EndpointState $fromState,
        public WebhookActivationTrigger $trigger,
        public ?string $webhookName,
        public ?string $eventName,
        public \DateTimeImmutable $occurredAt,
        public ?\DateTimeImmutable $clearedSuspendedSince = null,
    ) {
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function getTrigger(): string
    {
        return $this->trigger->value;
    }

    public function getClearedSuspendedSince(): ?string
    {
        return $this->clearedSuspendedSince?->format(\DateTimeInterface::ATOM);
    }
}
