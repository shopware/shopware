<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\SalesChannel\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SalesChannel\Api\SalesChannelMaintenancePasswordController;
use Shopware\Core\System\SalesChannel\Maintenance\MaintenancePasswordService;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelException;
use Shopware\Core\Test\Stub\DataAbstractionLayer\StaticEntityRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(SalesChannelMaintenancePasswordController::class)]
class SalesChannelMaintenancePasswordControllerTest extends TestCase
{
    private Context $adminContext;

    protected function setUp(): void
    {
        $this->adminContext = Context::createDefaultContext(new AdminApiSource(null));
    }

    public function testStatusReportsWhetherAPasswordIsSet(): void
    {
        $salesChannelId = Uuid::randomHex();
        $repository = StaticEntityRepository::of(SalesChannelCollection::class, [[$salesChannelId], [$salesChannelId]]);

        $response = $this->createController($repository)->status($this->adminContext, $salesChannelId);

        static::assertSame('{"isSet":true}', $response->getContent());
    }

    public function testStatusIsOnlyAvailableForAdminApiSources(): void
    {
        $this->expectExceptionObject(SalesChannelException::maintenancePasswordInvalidSource());

        $this->createController()->status(Context::createDefaultContext(), Uuid::randomHex());
    }

    public function testSavePassesThePasswordToTheService(): void
    {
        $salesChannelId = Uuid::randomHex();
        $repository = StaticEntityRepository::of(SalesChannelCollection::class, [[$salesChannelId]]);

        $response = $this->createController($repository)
            ->save($this->createSaveRequest(['password' => 'a-valid-password']), $this->adminContext, $salesChannelId);

        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode());
        static::assertSame([[['id' => $salesChannelId, 'maintenancePassword' => 'a-valid-password']]], $repository->updates);
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('invalidPasswordPayloadProvider')]
    public function testSaveRejectsAPasswordThatIsNoString(array $payload): void
    {
        $this->expectExceptionObject(SalesChannelException::maintenancePasswordInvalidLength());

        $this->createController()->save($this->createSaveRequest($payload), $this->adminContext, Uuid::randomHex());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidPasswordPayloadProvider(): iterable
    {
        yield 'missing password' => [[]];
        yield 'password is not a string' => [['password' => 123456789012]];
    }

    public function testSaveIsOnlyAvailableForAdminApiSources(): void
    {
        $this->expectExceptionObject(SalesChannelException::maintenancePasswordInvalidSource());

        $this->createController()
            ->save($this->createSaveRequest(['password' => 'a-valid-password']), Context::createDefaultContext(), Uuid::randomHex());
    }

    /**
     * @param StaticEntityRepository<SalesChannelCollection>|null $repository
     */
    private function createController(?StaticEntityRepository $repository = null): SalesChannelMaintenancePasswordController
    {
        return new SalesChannelMaintenancePasswordController(new MaintenancePasswordService(
            $repository ?? StaticEntityRepository::of(SalesChannelCollection::class),
            'app-secret'
        ));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function createSaveRequest(array $payload): Request
    {
        return new Request([], [], [], [], [], [], json_encode($payload, \JSON_THROW_ON_ERROR));
    }
}
