<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\System\SalesChannel\Api;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('discovery')]
class SalesChannelMaintenancePasswordWriteProtectionTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    public function testDedicatedEndpointStoresAHashOfThePassword(): void
    {
        $url = '/api/_action/sales-channel/' . TestDefaults::SALES_CHANNEL . '/maintenance-password';

        $this->getBrowser()->jsonRequest('POST', $url, ['password' => 'a-valid-password']);
        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_NO_CONTENT, $response->getStatusCode(), (string) $response->getContent());

        $passwordHash = static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT maintenance_password FROM sales_channel WHERE id = :id',
            ['id' => Uuid::fromHexToBytes(TestDefaults::SALES_CHANNEL)]
        );
        static::assertIsString($passwordHash);
        static::assertTrue(password_verify('a-valid-password', $passwordHash));

        $this->getBrowser()->jsonRequest('GET', $url);
        static::assertSame('{"isSet":true}', $this->getBrowser()->getResponse()->getContent());
    }

    #[DataProvider('protectedFieldProvider')]
    public function testGenericAdminApiWriteIsRejected(string $field): void
    {
        $this->getBrowser()->jsonRequest('PATCH', '/api/sales-channel/' . TestDefaults::SALES_CHANNEL, [
            $field => 'a-password-skipping-the-validation',
        ]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        static::assertStringContainsString('This field is write-protected.', (string) $response->getContent());
    }

    #[DataProvider('protectedFieldProvider')]
    public function testSyncApiWriteIsRejected(string $field): void
    {
        $this->getBrowser()->jsonRequest('POST', '/api/_action/sync', [
            [
                'action' => 'upsert',
                'entity' => 'sales_channel',
                'payload' => [
                    ['id' => TestDefaults::SALES_CHANNEL, $field => 'a-password-skipping-the-validation'],
                ],
            ],
        ]);

        $response = $this->getBrowser()->getResponse();
        static::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), (string) $response->getContent());
        static::assertStringContainsString('This field is write-protected.', (string) $response->getContent());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function protectedFieldProvider(): iterable
    {
        yield 'the password can only be set through the dedicated endpoint' => ['maintenancePassword'];
        yield 'the password generation is only rotated by the system' => ['maintenancePasswordGeneration'];
    }
}
