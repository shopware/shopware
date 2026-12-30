<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DependencyInjection\CompilerPass;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\TwigControllerAllowlist;
use Shopware\Core\Framework\DependencyInjection\CompilerPass\TwigControllerAllowlistCompilerPass;
use Shopware\Core\Framework\DependencyInjection\DependencyInjectionException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Profiling\Controller\ProfilerController;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(TwigControllerAllowlistCompilerPass::class)]
class TwigControllerAllowlistCompilerPassTest extends TestCase
{
    public function testCollectsAllowedControllers(): void
    {
        $container = $this->createContainer();

        $profiler = new Definition(ProfilerController::class);
        $profiler->addTag(TwigControllerAllowlistCompilerPass::ALLOWED_CONTROLLER_TAG, [
            'controller' => '\\' . ProfilerController::class . '::explainAction',
        ]);
        $container->setDefinition(ProfilerController::class, $profiler);

        $duplicate = new Definition(\stdClass::class);
        $duplicate->addTag(TwigControllerAllowlistCompilerPass::ALLOWED_CONTROLLER_TAG, [
            'controller' => ProfilerController::class . '::explainAction',
        ]);
        $container->setDefinition('duplicate.controller', $duplicate);

        (new TwigControllerAllowlistCompilerPass())->process($container);

        static::assertSame(
            [ProfilerController::class . '::explainAction'],
            $container->getDefinition(TwigControllerAllowlist::class)->getArgument(0),
        );
    }

    public function testMissingAllowlistIsIgnored(): void
    {
        $container = new ContainerBuilder();

        (new TwigControllerAllowlistCompilerPass())->process($container);

        static::assertFalse($container->hasDefinition(TwigControllerAllowlist::class));
    }

    public function testTagWithoutControllerAttributeIsRejected(): void
    {
        $container = $this->createContainer();
        $definition = new Definition(\stdClass::class);
        $definition->addTag(TwigControllerAllowlistCompilerPass::ALLOWED_CONTROLLER_TAG);
        $container->setDefinition('incomplete.controller', $definition);

        $this->expectExceptionObject(DependencyInjectionException::twigControllerTagMissingController('incomplete.controller'));

        (new TwigControllerAllowlistCompilerPass())->process($container);
    }

    #[DataProvider('malformedControllers')]
    public function testMalformedControllerIsRejected(string $controller): void
    {
        $container = $this->createContainer();
        $definition = new Definition(\stdClass::class);
        $definition->addTag(TwigControllerAllowlistCompilerPass::ALLOWED_CONTROLLER_TAG, [
            'controller' => $controller,
        ]);
        $container->setDefinition('incomplete.controller', $definition);

        $this->expectExceptionObject(DependencyInjectionException::twigControllerTagMissingController('incomplete.controller'));

        (new TwigControllerAllowlistCompilerPass())->process($container);
    }

    /**
     * @return \Generator<string, array{string}>
     */
    public static function malformedControllers(): \Generator
    {
        yield 'class without method' => [ProfilerController::class];
        yield 'separator only' => ['::'];
        yield 'class without method after separator' => [ProfilerController::class . '::'];
        yield 'method without class' => ['::explainAction'];
        yield 'leading namespace separator without class' => ['\\::explainAction'];
        yield 'two separators' => [ProfilerController::class . '::explainAction::other'];
    }

    private function createContainer(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $allowlist = new Definition(TwigControllerAllowlist::class);
        $allowlist->setArguments([[]]);
        $container->setDefinition(TwigControllerAllowlist::class, $allowlist);

        return $container;
    }
}
