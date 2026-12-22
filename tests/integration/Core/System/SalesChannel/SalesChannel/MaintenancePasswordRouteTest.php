<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\System\SalesChannel\SalesChannel;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('discovery')]
class MaintenancePasswordRouteTest extends TestCase
{
    use IntegrationTestBehaviour;
    use SalesChannelApiTestBehaviour;

    private const PASSWORD = 'correct-horse-battery';

    public function testMaintenanceErrorTellsWhetherThePasswordCanBeUsed(): void
    {
        $browser = $this->createSalesChannelBrowser(salesChannelOverrides: ['maintenance' => true, 'maintenancePassword' => self::PASSWORD]);

        $browser->request('GET', '/store-api/context');

        $error = $this->getError($browser, Response::HTTP_SERVICE_UNAVAILABLE);
        static::assertSame(ApiException::API_SALES_CHANNEL_MAINTENANCE_MODE, $error['code']);
        static::assertTrue($error['meta']['parameters']['passwordProtected']);
    }

    public function testMaintenanceErrorWithoutPassword(): void
    {
        $browser = $this->createSalesChannelBrowser(salesChannelOverrides: ['maintenance' => true]);

        $browser->request('GET', '/store-api/context');

        $error = $this->getError($browser, Response::HTTP_SERVICE_UNAVAILABLE);
        static::assertFalse($error['meta']['parameters']['passwordProtected']);
    }

    public function testCorrectPasswordGrantsTheContextTokenAccess(): void
    {
        $browser = $this->createSalesChannelBrowser(salesChannelOverrides: ['maintenance' => true, 'maintenancePassword' => self::PASSWORD]);
        $token = $browser->getServerParameter('HTTP_' . PlatformRequest::HEADER_CONTEXT_TOKEN);

        $browser->jsonRequest('POST', '/store-api/maintenance/password', ['password' => self::PASSWORD]);

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        static::assertSame($token, $browser->getResponse()->headers->get(PlatformRequest::HEADER_CONTEXT_TOKEN));

        $browser->request('GET', '/store-api/context');

        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
    }

    public function testIncorrectPasswordDoesNotGrantAccess(): void
    {
        $browser = $this->createSalesChannelBrowser(salesChannelOverrides: ['maintenance' => true, 'maintenancePassword' => self::PASSWORD]);

        $browser->jsonRequest('POST', '/store-api/maintenance/password', ['password' => 'incorrect-password']);

        static::assertSame(SalesChannelException::MAINTENANCE_PASSWORD_INVALID, $this->getError($browser, Response::HTTP_UNAUTHORIZED)['code']);

        $browser->request('GET', '/store-api/context');

        $this->getError($browser, Response::HTTP_SERVICE_UNAVAILABLE);
    }

    public function testChangingThePasswordRevokesTheGrant(): void
    {
        $browser = $this->createSalesChannelBrowser(salesChannelOverrides: ['maintenance' => true, 'maintenancePassword' => self::PASSWORD]);
        $browser->jsonRequest('POST', '/store-api/maintenance/password', ['password' => self::PASSWORD]);
        static::assertSame(Response::HTTP_OK, $browser->getResponse()->getStatusCode());

        static::getContainer()->get('sales_channel.repository')->update(
            [['id' => $this->getSalesChannelApiSalesChannelId(), 'maintenancePassword' => 'another-correct-password']],
            Context::createDefaultContext()
        );

        $browser->request('GET', '/store-api/context');

        $this->getError($browser, Response::HTTP_SERVICE_UNAVAILABLE);
    }

    /**
     * @return array<string, mixed>
     */
    private function getError(KernelBrowser $browser, int $statusCode): array
    {
        $response = $browser->getResponse();
        static::assertSame($statusCode, $response->getStatusCode(), (string) $response->getContent());

        $data = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        static::assertIsArray($data);
        static::assertIsArray($data['errors'][0] ?? null);

        return $data['errors'][0];
    }
}
