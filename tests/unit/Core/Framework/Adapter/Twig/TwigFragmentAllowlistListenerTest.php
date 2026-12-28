<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Adapter\Twig\TwigControllerAllowlist;
use Shopware\Core\Framework\Adapter\Twig\TwigFragmentAllowlistListener;
use Shopware\Core\Framework\Api\Controller\ApiController;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Shopware\Core\Profiling\Controller\ProfilerController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(TwigFragmentAllowlistListener::class)]
class TwigFragmentAllowlistListenerTest extends TestCase
{
    public function testFragmentRequestDropsPrivilegedAttributesAndRejectsUnknownController(): void
    {
        $listener = $this->createListener();
        $request = Request::create('/_fragment');
        $request->attributes->set('_controller', '\\' . ApiController::class . '::clone');
        $request->attributes->set('_route', 'api.clone');
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, ['storefront']);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ACL, ['product:create']);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_TWIG_ALLOWED_CONTROLLER, true);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT, 'template-context');
        $request->attributes->set(PlatformRequest::ATTRIBUTE_EFFECTIVE_CONTEXT_OBJECT, 'template-effective-context');
        $request->attributes->set(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT, 'template-sales-channel-context');
        $request->attributes->set(PlatformRequest::ATTRIBUTE_EFFECTIVE_SALES_CHANNEL_CONTEXT_OBJECT, 'template-effective-sales-channel-context');
        $request->attributes->set('_route_params', [
            PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => ['storefront'],
            PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT => 'template-context',
            PlatformRequest::ATTRIBUTE_EFFECTIVE_CONTEXT_OBJECT => 'template-effective-context',
            PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT => 'template-sales-channel-context',
            PlatformRequest::ATTRIBUTE_EFFECTIVE_SALES_CHANNEL_CONTEXT_OBJECT => 'template-effective-sales-channel-context',
            'context' => 'ordinary-argument',
            'id' => '1',
        ]);

        try {
            $listener->onKernelRequest($this->requestEvent($request));
            static::fail('An unknown fragment controller must be rejected.');
        } catch (AdapterException $exception) {
            static::assertTrue($exception->is(AdapterException::TWIG_CONTROLLER_NOT_ALLOWED));
        }

        static::assertFalse($request->attributes->has('_route'));
        static::assertFalse($request->attributes->has(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE));
        static::assertFalse($request->attributes->has(PlatformRequest::ATTRIBUTE_ACL));
        static::assertFalse($request->attributes->has(PlatformRequest::ATTRIBUTE_TWIG_ALLOWED_CONTROLLER));
        static::assertFalse($request->attributes->has(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT));
        static::assertFalse($request->attributes->has(PlatformRequest::ATTRIBUTE_EFFECTIVE_CONTEXT_OBJECT));
        static::assertFalse($request->attributes->has(PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT));
        static::assertFalse($request->attributes->has(PlatformRequest::ATTRIBUTE_EFFECTIVE_SALES_CHANNEL_CONTEXT_OBJECT));
        static::assertSame([
            'context' => 'ordinary-argument',
            'id' => '1',
        ], $request->attributes->get('_route_params'));
    }

    public function testAllowedControllerSkipsRouteScopeValidation(): void
    {
        $listener = $this->createListener();
        $request = Request::create('/_fragment');
        $request->attributes->set('_controller', [ProfilerController::class, 'explainAction']);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, ['storefront']);
        $request->attributes->set('_check_controller_is_allowed', false);
        $request->attributes->set('_route_params', [
            PlatformRequest::ATTRIBUTE_ACL => ['system:clear:cache'],
            'panelName' => 'db',
        ]);

        $listener->onKernelRequest($this->requestEvent($request));

        static::assertSame(ProfilerController::class . '::explainAction', $request->attributes->get('_controller'));
        static::assertTrue($request->attributes->get('_check_controller_is_allowed'));
        static::assertTrue($request->attributes->get(PlatformRequest::ATTRIBUTE_TWIG_ALLOWED_CONTROLLER));
        static::assertFalse($request->attributes->has(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE));
        static::assertSame(['panelName' => 'db'], $request->attributes->get('_route_params'));
    }

    public function testRequestWithoutAControllerIsRejected(): void
    {
        $request = Request::create('/_fragment');

        $this->expectExceptionObject(AdapterException::twigControllerNotAllowed('invalid'));

        $this->createListener()->onKernelRequest($this->requestEvent($request));
    }

    public function testOtherRequestsAreLeftUntouched(): void
    {
        $listener = $this->createListener();
        $request = Request::create('/');
        $request->attributes->set('_controller', ApiController::class . '::clone');
        $request->attributes->set(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE, ['storefront']);

        $listener->onKernelRequest($this->requestEvent($request));

        static::assertSame(ApiController::class . '::clone', $request->attributes->get('_controller'));
        static::assertSame(['storefront'], $request->attributes->get(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE));
        static::assertFalse($request->attributes->has(PlatformRequest::ATTRIBUTE_TWIG_ALLOWED_CONTROLLER));
    }

    private function createListener(): TwigFragmentAllowlistListener
    {
        return new TwigFragmentAllowlistListener(
            new TwigControllerAllowlist([ProfilerController::class . '::explainAction']),
            '/_fragment',
        );
    }

    private function requestEvent(Request $request): RequestEvent
    {
        return new RequestEvent(
            static::createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::SUB_REQUEST,
        );
    }
}
