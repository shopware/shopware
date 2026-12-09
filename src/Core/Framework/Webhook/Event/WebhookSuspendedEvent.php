<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Webhook\Event;

use Shopware\Core\Content\Flow\Dispatching\Aware\ScalarValuesAware;
use Shopware\Core\Framework\Event\FlowEventAware;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Webhook\Health\EndpointState;
use Shopware\Core\Framework\Webhook\Health\SuspensionCause;
use Shopware\Core\Framework\Webhook\Hookable;

/**
 * @internal
 */
#[Package('framework')]
final readonly class WebhookSuspendedEvent implements Hookable, FlowEventAware, ScalarValuesAware
{
    use WebhookHealthEventBehaviour;

    public const NAME = 'webhook.health.suspended';

    private const DETAIL_FIELDS = ['suspendedSince', 'cause'];

    public function __construct(
        public string $webhookId,
        public ?string $appId,
        public EndpointState $fromState,
        public \DateTimeImmutable $suspendedSince,
        public SuspensionCause $cause,
        public ?string $webhookName,
        public ?string $eventName,
        public \DateTimeImmutable $occurredAt,
    ) {
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function getCause(): string
    {
        return $this->cause->value;
    }

    public function getSuspendedSince(): string
    {
        return $this->suspendedSince->format(\DateTimeInterface::ATOM);
    }
}
