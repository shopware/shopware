<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Payment\Cart\Recurring;

use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Struct;

/**
 * This is an experimental payment struct to make generic subscription information available without relying on a payment handler to a specific subscription extensions
 */
#[Package('checkout')]
class RecurringDataStruct extends Struct
{
    /**
     * @internal
     *
     * @param list<string> $subscriptionIds
     */
    public function __construct(
        /**
         * @deprecated tag:v6.8.0 - Will be removed, use `subscriptionIds` instead
         */
        protected string $subscriptionId,
        /**
         * @deprecated tag:v6.8.0 - Will be removed, use `subscriptionIds` instead
         */
        protected \DateTimeInterface $nextSchedule,
        protected array $subscriptionIds = [],
    ) {
        if ($subscriptionIds === []) {
            $this->subscriptionIds = [$subscriptionId];
        }
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed, use `getSubscriptionIds()` instead
     */
    public function getSubscriptionId(): string
    {
        Feature::triggerDeprecationOrThrow('v6.8.0.0', Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.8.0.0', 'getSubscriptionIds()'));

        return $this->subscriptionId;
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed, use `getSubscriptionIds()` instead
     */
    public function getNextSchedule(): \DateTimeInterface
    {
        Feature::triggerDeprecationOrThrow('v6.8.0.0', Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.8.0.0', 'getSubscriptionIds()'));

        return $this->nextSchedule;
    }

    /**
     * @return list<string>
     */
    public function getSubscriptionIds(): array
    {
        return $this->subscriptionIds;
    }
}
