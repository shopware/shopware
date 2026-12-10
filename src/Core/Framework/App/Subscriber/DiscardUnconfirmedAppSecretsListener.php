<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App\Subscriber;

use Shopware\Core\Framework\App\Lifecycle\Registration\AppRegistrationService;
use Shopware\Core\Framework\App\Recovery\AppSecretStore;
use Shopware\Core\Framework\App\ShopId\ShopIdDeletedEvent;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * Deleting the shop id abandons every registration keyed to it, so unconfirmed secret candidates can
 * never repair one again — discard them before the apps are re-registered or removed under the new
 * identity. Same-identity moves never delete the shop id, so they keep their candidates for recovery.
 */
#[Package('framework')]
class DiscardUnconfirmedAppSecretsListener
{
    public function __construct(
        private readonly AppSecretStore $appSecretStore,
    ) {
    }

    public function __invoke(ShopIdDeletedEvent $event): void
    {
        $this->appSecretStore->forgetType(AppRegistrationService::APP_SECRET_TYPE_UNCONFIRMED);
    }
}
