<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig\Extension;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Adapter\Twig\Extension\TwigControllerExtension;
use Shopware\Core\Framework\Adapter\Twig\TwigControllerAllowlist;
use Shopware\Core\Framework\Adapter\Twig\TwigFragmentRuntime;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Shopware\Core\Profiling\Controller\ProfilerController;
use Shopware\Core\SalesChannelRequest;
use Symfony\Bridge\Twig\Extension\HttpKernelExtension;
use Symfony\Component\HttpKernel\Controller\ControllerReference;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(TwigControllerExtension::class)]
class TwigControllerExtensionTest extends TestCase
{
    private const ALLOWED_CONTROLLER = ProfilerController::class . '::explainAction';

    #[DataProvider('rejectedControllers')]
    public function testRejectsControllersThatAreNotAllowed(string $controller): void
    {
        $extension = $this->createExtension();

        $this->expectExceptionObject(AdapterException::twigControllerNotAllowed(ltrim($controller, '\\')));

        $extension->controller($controller, [
            '_routeScope' => ['storefront'],
            'command' => 'id',
        ]);
    }

    /**
     * @return \Generator<string, array{string}>
     */
    public static function rejectedControllers(): \Generator
    {
        yield 'plain php function' => ['shell_exec'];
        yield 'plain php function with leading namespace separator' => ['\\shell_exec'];
        yield 'admin api action' => ['Shopware\\Core\\Framework\\Api\\Controller\\ApiController::clone'];
        yield 'scope whitelisted storefront action' => ['Shopware\\Core\\Checkout\\Payment\\Controller\\PaymentController::finalizeTransaction'];
        yield 'arbitrary service method' => ['Doctrine\\DBAL\\Connection::fetchOne'];
    }

    public function testAllowedControllerDropsPrivilegedAttributes(): void
    {
        $extension = $this->createExtension();

        $reference = $extension->controller('\\' . self::ALLOWED_CONTROLLER, [
            'profilerToken' => 'token',
            'panelName' => 'app.connection_collector',
            'context' => 'ordinary-argument',
            '_controller' => 'shell_exec',
            '_route' => 'api.clone',
            '_routeScope' => ['storefront'],
            '_acl' => ['product:create'],
            '_check_controller_is_allowed' => false,
            PlatformRequest::ATTRIBUTE_LOGIN_REQUIRED => true,
            PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT => 'template-context',
            PlatformRequest::ATTRIBUTE_EFFECTIVE_CONTEXT_OBJECT => 'template-effective-context',
            PlatformRequest::ATTRIBUTE_SALES_CHANNEL_CONTEXT_OBJECT => 'template-sales-channel-context',
            PlatformRequest::ATTRIBUTE_EFFECTIVE_SALES_CHANNEL_CONTEXT_OBJECT => 'template-effective-sales-channel-context',
            PlatformRequest::ATTRIBUTE_EFFECTIVE_CART_OBJECT => 'template-cart',
            PlatformRequest::ATTRIBUTE_IS_ALLOWED_IN_MAINTENANCE => true,
            PlatformRequest::ATTRIBUTE_SALES_CHANNEL_ID => 'template-sales-channel',
            PlatformRequest::ATTRIBUTE_IMITATING_USER_ID => 'template-user',
            PlatformRequest::ATTRIBUTE_CRITERIA => 'template-criteria',
            PlatformRequest::ATTRIBUTE_ENTITY => 'product',
            PlatformRequest::ATTRIBUTE_ALLOW_ORDER_RESTORATION => true,
            PlatformRequest::ATTRIBUTE_CONTEXT_TOKEN_REQUIRED => false,
            PlatformRequest::ATTRIBUTE_OAUTH_USER_ID => 'template-user',
            PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID => 'template-client',
            PlatformRequest::ATTRIBUTE_OAUTH_PRE_AUTHENTICATED => true,
            SalesChannelRequest::ATTRIBUTE_IS_SALES_CHANNEL_REQUEST => true,
            SalesChannelRequest::ATTRIBUTE_SALES_CHANNEL_MAINTENANCE_IP_ALLOWLIST => ['127.0.0.1'],
            'auth_required' => false,
        ], [
            'connection' => 'default',
        ]);

        static::assertSame(self::ALLOWED_CONTROLLER, $reference->controller);
        static::assertSame([
            'profilerToken' => 'token',
            'panelName' => 'app.connection_collector',
            'context' => 'ordinary-argument',
            '_check_controller_is_allowed' => true,
        ], $reference->attributes);
        static::assertSame(['connection' => 'default'], $reference->query);
    }

    public function testOverridesSymfonyControllerFunction(): void
    {
        $twig = new Environment(new ArrayLoader());
        $twig->addExtension(new HttpKernelExtension());
        $twig->addExtension($this->createExtension());

        $function = $twig->getFunction('controller');
        static::assertNotNull($function);
        $render = $twig->getFunction('render');
        static::assertNotNull($render);
        static::assertSame([TwigFragmentRuntime::class, 'renderFragment'], $render->getCallable());
        $fragmentUri = $twig->getFunction('fragment_uri');
        static::assertNotNull($fragmentUri);
        static::assertSame([TwigFragmentRuntime::class, 'generateFragmentUri'], $fragmentUri->getCallable());
        $callable = $function->getCallable();
        static::assertInstanceOf(\Closure::class, $callable);

        $reference = $callable('\\' . self::ALLOWED_CONTROLLER, [
            'profilerToken' => 'token',
            '_routeScope' => ['storefront'],
        ]);
        static::assertInstanceOf(ControllerReference::class, $reference);
        static::assertSame(self::ALLOWED_CONTROLLER, $reference->controller);
        static::assertSame([
            'profilerToken' => 'token',
            '_check_controller_is_allowed' => true,
        ], $reference->attributes);

        $this->expectExceptionObject(AdapterException::twigControllerNotAllowed('shell_exec'));
        $callable('shell_exec');
    }

    private function createExtension(): TwigControllerExtension
    {
        return new TwigControllerExtension(new TwigControllerAllowlist([self::ALLOWED_CONTROLLER]));
    }
}
