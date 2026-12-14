<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Installer\Controller;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Installer\Controller\FinishController;
use Shopware\Core\Installer\Finish\SystemLocker;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(FinishController::class)]
class FinishControllerTest extends TestCase
{
    public function testFinishWithCompletedParameterRendersTemplate(): void
    {
        $systemLocker = $this->createMock(SystemLocker::class);
        $systemLocker
            ->expects($this->never())
            ->method('lock');

        $controller = $this->getMockBuilder(FinishController::class)
            ->setConstructorArgs([
                $systemLocker,
                new Client(),
                'https://www.shopware.com',
                new NativeClock(),
                'admin',
            ])
            ->onlyMethods(['renderInstaller'])
            ->getMock();

        $controller
            ->expects($this->once())
            ->method('renderInstaller')
            ->with('@Installer/installer/finish.html.twig', [])
            ->willReturn(new Response('rendered'));

        $request = new Request(['completed' => '1']);

        $response = $controller->finish($request);

        static::assertSame(Response::HTTP_OK, $response->getStatusCode());
        static::assertSame('rendered', $response->getContent());
    }

    public function testFinishLocksSystemAndRedirectsWithCookie(): void
    {
        $systemLocker = $this->createMock(SystemLocker::class);
        $systemLocker
            ->expects($this->once())
            ->method('lock');

        $controller = $this->createController($this->createLoginClient(), systemLocker: $systemLocker);

        $response = $controller->finish($this->createRequestWithAdminUser());

        static::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        static::assertSame('https://www.shopware.com/admin', $response->headers->get('Location'));

        $cookies = $response->headers->getCookies();
        static::assertCount(1, $cookies);

        static::assertSame('bearerAuth', $cookies[0]->getName());
    }

    #[TestDox('ignores a configured custom admin path once the major flag is active')]
    public function testFinishIgnoresCustomAdminPathWithMajorFlagActive(): void
    {
        $controller = $this->createController(
            $this->createLoginClient(),
            appUrl: 'https://example.com/shop',
            adminPathName: 'custom-admin',
        );

        $response = $controller->finish($this->createRequestWithAdminUser());

        static::assertSame('https://example.com/shop/admin', $response->headers->get('Location'));

        $cookies = $response->headers->getCookies();
        static::assertCount(1, $cookies);
        static::assertSame('/shop/admin', $cookies[0]->getPath());
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    #[TestDox('uses a configured custom admin path for the redirect and the cookie path')]
    public function testFinishUsesCustomAdminPathForRedirectAndCookiePath(): void
    {
        $controller = $this->createController(
            $this->createLoginClient(),
            appUrl: 'https://example.com/shop',
            adminPathName: 'custom-admin',
        );

        $response = $controller->finish($this->createRequestWithAdminUser());

        static::assertSame('https://example.com/shop/custom-admin', $response->headers->get('Location'));

        $cookies = $response->headers->getCookies();
        static::assertCount(1, $cookies);
        static::assertSame('/shop/custom-admin', $cookies[0]->getPath());
    }

    public function testFinishIgnoresTransferException(): void
    {
        $client = new Client(['handler' => new MockHandler([new TransferException()])]);
        $controller = $this->createController($client);

        $response = $controller->finish($this->createRequestWithAdminUser());

        static::assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        static::assertCount(0, $response->headers->getCookies());
    }

    private function createLoginClient(): Client
    {
        return new Client(['handler' => new MockHandler([new GuzzleResponse(
            body: json_encode([
                'access_token' => 'access',
                'refresh_token' => 'refresh',
                'expires_in' => 3600,
            ], \JSON_THROW_ON_ERROR)
        )])]);
    }

    private function createRequestWithAdminUser(): Request
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('ADMIN_USER', [
            'username' => 'admin',
            'password' => 'secret',
        ]);

        $request = new Request();
        $request->setSession($session);

        return $request;
    }

    private function createController(
        Client $client,
        string $appUrl = 'https://www.shopware.com',
        string $adminPathName = 'admin',
        ?SystemLocker $systemLocker = null,
    ): FinishController {
        return new FinishController(
            $systemLocker ?? static::createStub(SystemLocker::class),
            $client,
            $appUrl,
            new NativeClock(),
            $adminPathName,
        );
    }
}
