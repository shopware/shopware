<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Adapter\Twig\TwigControllerAllowlist;
use Shopware\Core\Framework\Adapter\Twig\TwigFragmentRuntime;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Shopware\Core\Profiling\Controller\ProfilerController;
use Symfony\Bridge\Twig\Extension\HttpKernelRuntime;
use Symfony\Component\HttpKernel\Controller\ControllerReference;
use Symfony\Component\HttpKernel\Fragment\FragmentHandler;
use Symfony\Component\HttpKernel\Fragment\FragmentUriGeneratorInterface;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(TwigFragmentRuntime::class)]
class TwigFragmentRuntimeTest extends TestCase
{
    private const ALLOWED_CONTROLLER = ProfilerController::class . '::explainAction';

    public function testControllerReferenceIsRebuiltBeforeRendering(): void
    {
        $reference = new ControllerReference('\\' . self::ALLOWED_CONTROLLER, [
            'profilerToken' => 'token',
            PlatformRequest::ATTRIBUTE_EFFECTIVE_CART_OBJECT => 'template-cart',
        ], ['connection' => 'default']);

        $handler = $this->createMock(FragmentHandler::class);
        $handler->expects($this->once())
            ->method('render')
            ->with(
                static::callback(static fn (ControllerReference $rendered): bool => $rendered !== $reference
                    && $rendered->controller === self::ALLOWED_CONTROLLER
                    && $rendered->attributes === ['profilerToken' => 'token', '_check_controller_is_allowed' => true]
                    && $rendered->query === ['connection' => 'default']),
                'inline',
                [],
            )
            ->willReturn('explained');

        static::assertSame('explained', $this->createRuntime($handler)->renderFragment($reference));
    }

    public function testReinitializedControllerReferenceIsRejected(): void
    {
        $reference = new ControllerReference(self::ALLOWED_CONTROLLER);
        // A template can call the constructor again on the reference that controller() returned.
        // @phpstan-ignore constructor.call
        $reference->__construct('shell_exec', ['command' => 'id']);

        $handler = $this->createMock(FragmentHandler::class);
        $handler->expects($this->never())->method('render');

        $this->expectExceptionObject(AdapterException::twigControllerNotAllowed('shell_exec'));

        $this->createRuntime($handler)->renderFragmentStrategy('esi', $reference);
    }

    public function testRouteUrlIsRenderedWithItsStrategy(): void
    {
        $handler = $this->createMock(FragmentHandler::class);
        $handler->expects($this->once())
            ->method('render')
            ->with('/widgets/menu', 'esi', ['ignore_errors' => false, 'alt' => '/widgets/fallback'])
            ->willReturn('menu');

        $runtime = $this->createRuntime($handler);

        static::assertSame('menu', $runtime->renderFragmentStrategy('esi', '/widgets/menu', [
            'ignore_errors' => false,
            'alt' => '/widgets/fallback',
        ]));
    }

    #[DataProvider('fragmentUris')]
    public function testFragmentUriIsRejectedBeforeRendering(string $uri): void
    {
        $handler = $this->createMock(FragmentHandler::class);
        $handler->expects($this->never())->method('render');

        $this->expectExceptionObject(AdapterException::twigFragmentUriNotAllowed());

        $this->createRuntime($handler)->renderFragment($uri);
    }

    #[DataProvider('fragmentUris')]
    public function testFragmentUriAsAltIsRejectedBeforeRendering(string $uri): void
    {
        $handler = $this->createMock(FragmentHandler::class);
        $handler->expects($this->never())->method('render');

        $this->expectExceptionObject(AdapterException::twigFragmentUriNotAllowed());

        $this->createRuntime($handler)->renderFragmentStrategy('esi', '/widgets/menu', ['alt' => $uri]);
    }

    public function testControllerReferenceAsAltIsChecked(): void
    {
        $handler = $this->createMock(FragmentHandler::class);
        $handler->expects($this->never())->method('render');

        $this->expectExceptionObject(AdapterException::twigControllerNotAllowed('shell_exec'));

        $this->createRuntime($handler)->renderFragment('/widgets/menu', ['alt' => new ControllerReference('shell_exec')]);
    }

    public function testAltThatIsNeitherUrlNorReferenceIsRejected(): void
    {
        $handler = $this->createMock(FragmentHandler::class);
        $handler->expects($this->never())->method('render');

        $this->expectExceptionObject(AdapterException::twigFragmentUriNotAllowed());

        $this->createRuntime($handler)->renderFragment('/widgets/menu', ['alt' => ['/_fragment']]);
    }

    public function testFragmentUriIsGeneratedOnlyForAnAllowedReference(): void
    {
        $generator = $this->createMock(FragmentUriGeneratorInterface::class);
        $generator->expects($this->once())
            ->method('generate')
            ->with(
                static::callback(static fn (ControllerReference $reference): bool => $reference->controller === self::ALLOWED_CONTROLLER
                    && $reference->attributes === ['_check_controller_is_allowed' => true]),
                null,
                false,
                true,
                true,
            )
            ->willReturn('/_fragment?_hash=signed');

        $runtime = $this->createRuntime(static::createStub(FragmentHandler::class), $generator);

        static::assertSame('/_fragment?_hash=signed', $runtime->generateFragmentUri(new ControllerReference(self::ALLOWED_CONTROLLER, [
            PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => ['api'],
        ])));

        $reference = new ControllerReference(self::ALLOWED_CONTROLLER);
        // @phpstan-ignore constructor.call
        $reference->__construct('shell_exec');

        $this->expectExceptionObject(AdapterException::twigControllerNotAllowed('shell_exec'));
        $runtime->generateFragmentUri($reference);
    }

    /**
     * @return \Generator<string, array{string}>
     */
    public static function fragmentUris(): \Generator
    {
        yield 'fragment path' => ['/_fragment'];
        yield 'fragment path with a query' => ['/_fragment?_path=1'];
        yield 'fragment path with a trailing slash' => ['/_fragment/'];
        yield 'absolute fragment url' => ['https://shop.example/_fragment'];
        yield 'fragment path below a base path' => ['/shop/_fragment'];
        yield 'relative fragment path' => ['_fragment?_path=1'];
        yield 'relative encoded fragment path' => ['%5ffragment?_path=1'];
        yield 'encoded fragment path' => ['/%5Ffragment?_path=1'];
    }

    private function createRuntime(FragmentHandler $handler, ?FragmentUriGeneratorInterface $generator = null): TwigFragmentRuntime
    {
        return new TwigFragmentRuntime(
            new HttpKernelRuntime($handler, $generator),
            new TwigControllerAllowlist([self::ALLOWED_CONTROLLER]),
            '/_fragment',
        );
    }
}
