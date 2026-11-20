<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Adapter\Twig\Extension;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Adapter\Twig\Extension\TwigControllerExtension;
use Shopware\Core\Framework\Adapter\Twig\TwigFragmentRuntime;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\PlatformRequest;
use Shopware\Tests\Integration\Core\Framework\Adapter\Twig\Extension\Fixture\AllowedFragmentController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;
use Twig\Error\RuntimeError;

/**
 * @internal
 */
#[Package('framework')]
class TwigControllerExtensionTest extends TestCase
{
    use KernelTestBehaviour;

    public function testPlatformTwigUsesTheShopwareControllerFunction(): void
    {
        $twig = static::getContainer()->get('twig');
        static::assertInstanceOf(Environment::class, $twig);

        $function = $twig->getFunction('controller');
        static::assertNotNull($function);
        $render = $twig->getFunction('render');
        static::assertNotNull($render);
        static::assertSame([TwigFragmentRuntime::class, 'renderFragment'], $render->getCallable());

        $callable = $function->getCallable();
        static::assertInstanceOf(\Closure::class, $callable);

        $reflection = new \ReflectionFunction($callable);
        static::assertSame(TwigControllerExtension::class, $reflection->getClosureScopeClass()?->getName());
    }

    #[DataProvider('rejectedControllers')]
    public function testTemplateCannotReferenceDisallowedController(string $controller): void
    {
        $twig = static::getContainer()->get('twig');
        static::assertInstanceOf(Environment::class, $twig);

        $template = $twig->createTemplate('{{ controller(\'' . addcslashes($controller, '\\') . '\') }}');

        try {
            $template->render();
            static::fail('The controller reference must be rejected before it is rendered.');
        } catch (RuntimeError $error) {
            $previous = $error->getPrevious();
            static::assertInstanceOf(AdapterException::class, $previous);
            static::assertTrue($previous->is(AdapterException::TWIG_CONTROLLER_NOT_ALLOWED));
        }
    }

    #[DataProvider('fragmentRenders')]
    public function testTemplateCannotRenderFragmentUri(string $function, string $uri): void
    {
        $twig = static::getContainer()->get('twig');
        static::assertInstanceOf(Environment::class, $twig);

        $template = $twig->createTemplate('{{ ' . $function . '(\'' . $uri . '\') }}');

        try {
            $template->render();
            static::fail('A fragment URL must be rejected before it is rendered.');
        } catch (RuntimeError $error) {
            $previous = $error->getPrevious();
            static::assertInstanceOf(AdapterException::class, $previous);
            static::assertTrue($previous->is(AdapterException::TWIG_FRAGMENT_URI_NOT_ALLOWED));
        }
    }

    #[DataProvider('reinitializedReferenceRenders')]
    public function testTemplateCannotReinitializeAnAllowedReference(string $function): void
    {
        $twig = static::getContainer()->get('twig');
        static::assertInstanceOf(Environment::class, $twig);

        $controller = addcslashes(AllowedFragmentController::class . '::renderAction', '\\');
        $source = '{% set ref = controller(\'' . $controller . '\') %}{% do ref.__construct(\'shell_exec\', { command: \'id\' }) %}{{ ' . $function . '(ref) }}';

        try {
            $twig->createTemplate($source)->render();
            static::fail('A re-initialized controller reference must be rejected before it is rendered.');
        } catch (RuntimeError $error) {
            $previous = $error->getPrevious();
            static::assertInstanceOf(AdapterException::class, $previous);
            static::assertTrue($previous->is(AdapterException::TWIG_CONTROLLER_NOT_ALLOWED));
        }
    }

    #[DataProvider('fragmentRenders')]
    public function testTemplateCannotRenderFragmentUriAsAlt(string $function, string $uri): void
    {
        $twig = static::getContainer()->get('twig');
        static::assertInstanceOf(Environment::class, $twig);

        $template = $twig->createTemplate('{{ ' . $function . '(\'/widgets/fail\', { alt: \'' . $uri . '\' }) }}');

        try {
            $template->render();
            static::fail('A fragment URL must be rejected as alt before it is rendered.');
        } catch (RuntimeError $error) {
            $previous = $error->getPrevious();
            static::assertInstanceOf(AdapterException::class, $previous);
            static::assertTrue($previous->is(AdapterException::TWIG_FRAGMENT_URI_NOT_ALLOWED));
        }
    }

    public function testAllowedControllerRendersWithoutRouteScope(): void
    {
        $twig = static::getContainer()->get('twig');
        static::assertInstanceOf(Environment::class, $twig);
        $requestStack = static::getContainer()->get('request_stack');
        static::assertInstanceOf(RequestStack::class, $requestStack);

        $requestStack->push(Request::create('/'));

        try {
            $controller = addcslashes(AllowedFragmentController::class . '::renderAction', '\\');
            $output = $twig->createTemplate('{{ render(controller(\'' . $controller . '\')) }}')->render();
        } finally {
            $requestStack->pop();
        }

        static::assertSame('allowed-fragment-controller', $output);
    }

    public function testAllowlistedActionDoesNotReceiveATemplateContext(): void
    {
        $twig = static::getContainer()->get('twig');
        static::assertInstanceOf(Environment::class, $twig);
        $requestStack = static::getContainer()->get('request_stack');
        static::assertInstanceOf(RequestStack::class, $requestStack);

        $templateContext = Context::createDefaultContext();
        $templateContext->addState('template-chosen');
        $requestContext = Context::createDefaultContext();
        $requestContext->addState('request-resolved');

        $request = Request::create('/');
        $request->attributes->set(PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT, $requestContext);
        $request->attributes->set(PlatformRequest::ATTRIBUTE_EFFECTIVE_CONTEXT_OBJECT, $requestContext);
        $requestStack->push($request);

        $controller = addcslashes(AllowedFragmentController::class . '::renderContextAction', '\\');
        $source = '{{ render(controller(\'' . $controller . '\', {'
            . '\'sw-context\': templateContext,'
            . '\'sw-effective-context\': templateContext,'
            . 'label: \'kept\''
            . '})) }}';

        try {
            $output = $twig->createTemplate($source)->render(['templateContext' => $templateContext]);
        } finally {
            $requestStack->pop();
        }

        static::assertSame('none:kept', $output);
    }

    public function testAllowlistedActionKeepsAnArgumentNamedContext(): void
    {
        $twig = static::getContainer()->get('twig');
        static::assertInstanceOf(Environment::class, $twig);
        $requestStack = static::getContainer()->get('request_stack');
        static::assertInstanceOf(RequestStack::class, $requestStack);

        $requestStack->push(Request::create('/'));

        $controller = addcslashes(AllowedFragmentController::class . '::renderNamedContextArgumentAction', '\\');
        $source = '{{ render(controller(\'' . $controller . '\', { context: \'ordinary-argument\' })) }}';

        try {
            $output = $twig->createTemplate($source)->render();
        } finally {
            $requestStack->pop();
        }

        static::assertSame('ordinary-argument', $output);
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function fragmentRenders(): \Generator
    {
        yield 'inline fragment path' => ['render', '/_fragment'];
        yield 'inline fragment path with a query' => ['render', '/_fragment?_path=1'];
        yield 'esi fragment url' => ['render_esi', 'https://shop.example/_fragment'];
        yield 'relative fragment path' => ['render', '_fragment?_path=1'];
        yield 'relative encoded fragment path' => ['render_esi', '%5ffragment?_path=1'];
    }

    /**
     * @return \Generator<string, array{string}>
     */
    public static function reinitializedReferenceRenders(): \Generator
    {
        yield 'fragment uri' => ['fragment_uri'];
        yield 'inline render' => ['render'];
        yield 'esi render' => ['render_esi'];
    }

    /**
     * @return \Generator<string, array{string}>
     */
    public static function rejectedControllers(): \Generator
    {
        yield 'plain php function' => ['shell_exec'];
        yield 'admin api action' => ['Shopware\\Core\\Framework\\Api\\Controller\\ApiController::clone'];
        yield 'scope whitelisted storefront action' => ['Shopware\\Core\\Checkout\\Payment\\Controller\\PaymentController::finalizeTransaction'];
    }
}
