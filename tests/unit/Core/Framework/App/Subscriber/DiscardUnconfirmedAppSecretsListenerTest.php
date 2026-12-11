<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\App\Subscriber;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\Lifecycle\Registration\AppRegistrationService;
use Shopware\Core\Framework\App\Recovery\AppSecretStore;
use Shopware\Core\Framework\App\ShopId\ShopIdDeletedEvent;
use Shopware\Core\Framework\App\Subscriber\DiscardUnconfirmedAppSecretsListener;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(DiscardUnconfirmedAppSecretsListener::class)]
class DiscardUnconfirmedAppSecretsListenerTest extends TestCase
{
    public function testDiscardsUnconfirmedSecretsOfEveryPendingApp(): void
    {
        $appSecretStore = $this->createMock(AppSecretStore::class);
        $appSecretStore->expects($this->once())->method('forgetType')->with(AppRegistrationService::APP_SECRET_TYPE_UNCONFIRMED);

        $listener = new DiscardUnconfirmedAppSecretsListener($appSecretStore);
        $listener(new ShopIdDeletedEvent());
    }
}
