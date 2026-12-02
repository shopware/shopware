<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Webhook\Event;

use Shopware\Core\Content\Flow\Dispatching\Aware\ScalarValuesAware;
use Shopware\Core\Framework\Event\FlowEventAware;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Webhook\Health\DisabledOrigin;
use Shopware\Core\Framework\Webhook\Health\EndpointState;
use Shopware\Core\Framework\Webhook\Hookable;

/**
 * @internal
 */
#[Package('framework')]
final readonly class WebhookDisabledEvent implements Hookable, FlowEventAware, ScalarValuesAware
{
    use WebhookHealthEventBehaviour;

    public const NAME = 'webhook.health.disabled';

    private const DETAIL_FIELDS = ['origin'];

    public function __construct(
        public string $webhookId,
        public ?string $appId,
        public EndpointState $fromState,
        public DisabledOrigin $origin,
        public ?string $webhookName,
        public ?string $eventName,
        public \DateTimeImmutable $occurredAt,
    ) {
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function getOrigin(): string
    {
        return $this->origin->value;
    }
}
