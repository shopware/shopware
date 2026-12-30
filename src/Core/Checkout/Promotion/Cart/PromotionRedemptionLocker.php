<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Promotion\Cart;

use Shopware\Core\Checkout\Cart\Extension\CheckoutPlaceOrderExtension;
use Shopware\Core\Checkout\Promotion\Cart\Extension\LockExtension;
use Shopware\Core\Checkout\Promotion\PromotionException;
use Shopware\Core\Framework\Adapter\Database\ReplicaConnection;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * @internal
 */
#[Package('checkout')]
class PromotionRedemptionLocker implements EventSubscriberInterface
{
    private const LOCK_TTL = 5;

    public function __construct(private readonly LockFactory $lockFactory)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CheckoutPlaceOrderExtension::onPre() => 'acquireLocks',
            CheckoutPlaceOrderExtension::onError() => 'releaseLocks',
            CheckoutPlaceOrderExtension::onPost() => 'releaseLocks',
        ];
    }

    public function acquireLocks(CheckoutPlaceOrderExtension $extension): void
    {
        $locks = [];
        foreach ($extension->getCart()->getLineItems() as $lineItem) {
            if ($lineItem->getType() !== PromotionProcessor::LINE_ITEM_TYPE) {
                continue;
            }

            if (!$lineItem->getPayloadValue('limitedRedemptions')) {
                // no limited redemptions, no lock needed
                continue;
            }

            // A global redemption limit applies to all codes of a promotion.
            $code = $lineItem->getPayloadValue('code');
            $key = $lineItem->getPayloadValue('hasGlobalRedemptionLimit')
                ? $lineItem->getPayloadValue('promotionId')
                : (\is_string($code) && $code !== '' ? \mb_strtolower($code) : $lineItem->getPayloadValue('promotionId'));

            if (!\is_string($key) || $key === '') {
                continue;
            }

            if (isset($locks[$key])) {
                // probably multiple discounts of one promotion
                continue;
            }

            $lock = $this->lockFactory->createLock($this->getLockKey($key), self::LOCK_TTL);

            if (!$lock->acquire(true)) {
                throw PromotionException::promotionUsageLocked($key);
            }

            $locks[$key] = $lock;
        }

        if ($locks === []) {
            return;
        }

        ReplicaConnection::ensurePrimary();

        // Promotions cached before the lock can carry outdated redemption counts
        $extension->getCart()->getData()->remove(PromotionCollector::CACHE_KEY_CODE);
        $extension->getCart()->getData()->remove(PromotionCollector::CACHE_KEY_AUTO);

        $extension->addExtension(LockExtension::KEY, new LockExtension($locks));
    }

    public function releaseLocks(CheckoutPlaceOrderExtension $extension): void
    {
        $lockExtension = $extension->getExtensionOfType(LockExtension::KEY, LockExtension::class);
        if ($lockExtension === null) {
            return;
        }

        foreach ($lockExtension->locks as $lock) {
            $lock->release();
        }

        $extension->removeExtension(LockExtension::KEY);
    }

    public function getLockKey(string $promotionCodeOrId): string
    {
        return 'promotion-' . $promotionCodeOrId;
    }
}
