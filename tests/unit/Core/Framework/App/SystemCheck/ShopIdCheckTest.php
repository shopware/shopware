<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\App\SystemCheck;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\App\ShopId\Fingerprint\AppUrl;
use Shopware\Core\Framework\App\ShopId\Fingerprint\InstallationPath;
use Shopware\Core\Framework\App\ShopId\FingerprintComparisonResult;
use Shopware\Core\Framework\App\ShopId\FingerprintMatch;
use Shopware\Core\Framework\App\ShopId\FingerprintMismatch;
use Shopware\Core\Framework\App\ShopId\ShopIdProvider;
use Shopware\Core\Framework\App\SystemCheck\ShopIdCheck;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\SystemCheck\Check\Category;
use Shopware\Core\Framework\SystemCheck\Check\Status;
use Shopware\Core\Framework\SystemCheck\Check\SystemCheckExecutionContext;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ShopIdCheck::class)]
class ShopIdCheckTest extends TestCase
{
    private ShopIdProvider&Stub $shopIdProvider;

    private Connection&Stub $connection;

    private ShopIdCheck $check;

    private FingerprintComparisonResult $changedAppUrl;

    protected function setUp(): void
    {
        $this->shopIdProvider = static::createStub(ShopIdProvider::class);
        $this->connection = static::createStub(Connection::class);
        $this->check = new ShopIdCheck($this->shopIdProvider, $this->connection);

        $this->changedAppUrl = new FingerprintComparisonResult(
            [InstallationPath::IDENTIFIER => new FingerprintMatch(InstallationPath::IDENTIFIER, '/var/www/html', 100)],
            [AppUrl::IDENTIFIER => new FingerprintMismatch(AppUrl::IDENTIFIER, 'https://old.example', 'https://new.example', 100)],
            75,
        );
    }

    public function testTheShopIdIsValidWhenTheFingerprintsMatch(): void
    {
        $this->shopIdProvider->method('compareFingerprints')->willReturn(new FingerprintComparisonResult([], [], 75));

        $result = $this->check->run();

        static::assertSame(Status::OK, $result->status);
        static::assertTrue($result->healthy);
        static::assertSame([], $result->extra);
    }

    public function testTheShopIdIsValidWithoutAStoredShopId(): void
    {
        static::assertSame(Status::OK, $this->check->run()->status);
    }

    public function testAChangedShopIdIsValidWithoutRegisteredApps(): void
    {
        $this->shopIdProvider->method('compareFingerprints')->willReturn($this->changedAppUrl);

        $result = $this->check->run();

        static::assertSame(Status::OK, $result->status);
        static::assertTrue($result->healthy);
    }

    public function testAChangedShopIdPutsTheRegisteredAppsOnHold(): void
    {
        $this->shopIdProvider->method('compareFingerprints')->willReturn($this->changedAppUrl);
        $this->connection->method('fetchFirstColumn')->willReturn(['Acme Payments']);

        $result = $this->check->run();

        static::assertSame(Status::ERROR, $result->status);
        static::assertFalse($result->healthy);
        static::assertSame('The shop ID no longer matches this shop', $result->message);
        static::assertSame(['fingerprints' => $this->changedAppUrl, 'appsOnHold' => ['Acme Payments']], $result->extra);
    }

    public function testItIsAQuickAppCheck(): void
    {
        static::assertSame('ShopId', $this->check->name());
        static::assertSame(Category::EXTERNAL, $this->check->category());
        static::assertSame(['apps'], $this->check->tags());
        static::assertTrue($this->check->allowedToRunIn(SystemCheckExecutionContext::WEB));
        static::assertFalse($this->check->allowedToRunIn(SystemCheckExecutionContext::PRE_ROLLOUT));
    }
}
