<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Controller\Stub;

use Shopware\Core\PlatformRequest;
use Shopware\Storefront\Controller\TestSessionController;
use Shopware\Storefront\Framework\Routing\StorefrontRouteScope;
use Shopware\Tests\Unit\Storefront\Controller\StorefrontControllerRecorder;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @internal
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [StorefrontRouteScope::ID]])]
class TestSessionControllerStub extends TestSessionController
{
    private ?StorefrontControllerRecorder $recorder = null;

    public function recorder(): StorefrontControllerRecorder
    {
        return $this->recorder ??= new StorefrontControllerRecorder();
    }

    /**
     * @param array<string, mixed> $parameters
     */
    protected function redirectToRoute(string $route, array $parameters = [], int $status = Response::HTTP_FOUND): RedirectResponse
    {
        return $this->recorder()->redirectToRoute($route, $parameters, $status);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    protected function trans(string $snippet, array $parameters = []): string
    {
        return $snippet;
    }

    protected function addFlash(string $type, mixed $message): void
    {
        $this->recorder()->addFlash($type, $message);
    }
}
