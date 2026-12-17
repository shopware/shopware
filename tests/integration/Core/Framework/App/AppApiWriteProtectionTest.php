<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\App;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
class AppApiWriteProtectionTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    private AppFixture $appFixture;

    protected function setUp(): void
    {
        Feature::skipTestIfInActive('v6.8.0.0', $this);

        $appFixture = static::getContainer()->get(AppFixture::class);
        static::assertInstanceOf(AppFixture::class, $appFixture);
        $this->appFixture = $appFixture;
    }

    public function testAppCannotBeUpdatedThroughTheEntityApi(): void
    {
        $appId = $this->appFixture->createAppFromData(['active' => true])->getId();

        $this->getBrowser()->jsonRequest('PATCH', '/api/app/' . $appId, ['active' => false]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(), (string) $response->getContent());
        static::assertTrue($this->appFixture->getApp($appId)->isActive());
    }

    public function testAppCannotBeUpdatedThroughTheSyncApi(): void
    {
        $appId = $this->appFixture->createAppFromData(['active' => true])->getId();

        $this->getBrowser()->jsonRequest('POST', '/api/_action/sync', [
            ['action' => 'upsert', 'entity' => 'app', 'payload' => [['id' => $appId, 'active' => false]]],
        ]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(), (string) $response->getContent());
        static::assertTrue($this->appFixture->getApp($appId)->isActive());
    }

    #[DataProvider('appDataEntityPaths')]
    public function testAppDataCannotBeDeletedThroughTheEntityApi(string $entityPath): void
    {
        $this->getBrowser()->jsonRequest('DELETE', '/api/' . $entityPath . '/' . Uuid::randomHex());

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * @return iterable<array{string}>
     */
    public static function appDataEntityPaths(): iterable
    {
        yield ['app-action-button'];
        yield ['app-action-button-translation'];
        yield ['app-cms-block'];
        yield ['app-cms-block-translation'];
        yield ['app-flow-action'];
        yield ['app-flow-action-translation'];
        yield ['app-flow-event'];
        yield ['app-payment-method'];
        yield ['app-script-condition'];
        yield ['app-script-condition-translation'];
        yield ['app-shipping-method'];
        yield ['app-template'];
        yield ['app-translation'];
    }
}
