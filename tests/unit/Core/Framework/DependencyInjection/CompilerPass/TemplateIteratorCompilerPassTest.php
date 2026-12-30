<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DependencyInjection\CompilerPass;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\TemplateIterator;
use Shopware\Core\Framework\DependencyInjection\CompilerPass\TemplateIteratorCompilerPass;
use Shopware\Core\Framework\Log\Package;
use Symfony\Bundle\TwigBundle\TemplateIterator as SymfonyTemplateIterator;
use Symfony\Component\DependencyInjection\Compiler\DecoratorServicePass;
use Symfony\Component\DependencyInjection\Compiler\ResolveReferencesToAliasesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(TemplateIteratorCompilerPass::class)]
class TemplateIteratorCompilerPassTest extends TestCase
{
    public function testTransfersSymfonyTemplateIteratorConfiguration(): void
    {
        $container = new ContainerBuilder();
        $innerId = TemplateIterator::class . '.inner';

        $container->setDefinition($innerId, new Definition(SymfonyTemplateIterator::class, [
            new Reference('kernel'),
            ['/path/to/email' => 'email'],
            '/path/to/default',
            ['*.twig'],
        ]));

        $iteratorDefinition = new Definition(TemplateIterator::class, [
            new Reference($innerId),
            ['Storefront' => 'Shopware\\Storefront\\Storefront'],
            ['Storefront' => ['path' => '/storefront']],
        ]);
        $container->setDefinition(TemplateIterator::class, $iteratorDefinition);

        (new TemplateIteratorCompilerPass())->process($container);

        static::assertNull($iteratorDefinition->getArgument(0));
        static::assertSame(['/path/to/email' => 'email'], $iteratorDefinition->getArgument(3));
        static::assertSame('/path/to/default', $iteratorDefinition->getArgument(4));
        static::assertSame(['*.twig'], $iteratorDefinition->getArgument(5));
    }

    public function testKeepsCustomInnerTemplateIteratorUntouched(): void
    {
        $container = new ContainerBuilder();
        $innerId = TemplateIterator::class . '.inner';
        $innerReference = new Reference($innerId);

        $container->setDefinition($innerId, new Definition(\stdClass::class));
        $iteratorDefinition = new Definition(TemplateIterator::class, [
            $innerReference,
            [],
            [],
        ]);
        $container->setDefinition(TemplateIterator::class, $iteratorDefinition);

        (new TemplateIteratorCompilerPass())->process($container);

        static::assertSame($innerReference, $iteratorDefinition->getArgument(0));
        static::assertCount(3, $iteratorDefinition->getArguments());
    }

    public function testTransfersConfigurationWhenTemplateIteratorIsDirectlyDecorated(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('twig.template_iterator', new Definition(SymfonyTemplateIterator::class, [
            new Reference('kernel'),
            ['/path/to/email' => 'email'],
            '/path/to/default',
            ['*.twig'],
        ]));

        $container->setDefinition(TemplateIterator::class, (new Definition(TemplateIterator::class, [
            new Reference(TemplateIterator::class . '.inner'),
            [],
            [],
        ]))->setDecoratedService('twig.template_iterator'));

        $container->setDefinition('app.custom_template_iterator', (new Definition(\stdClass::class, [
            new Reference('app.custom_template_iterator.inner'),
        ]))->setDecoratedService(TemplateIterator::class));

        (new DecoratorServicePass())->process($container);
        (new ResolveReferencesToAliasesPass())->process($container);
        (new TemplateIteratorCompilerPass())->process($container);

        $decoratedIterator = $container->getDefinition('app.custom_template_iterator.inner');
        static::assertSame(TemplateIterator::class, $decoratedIterator->getClass());
        static::assertNull($decoratedIterator->getArgument(0));
        static::assertSame(['/path/to/email' => 'email'], $decoratedIterator->getArgument(3));
        static::assertSame('/path/to/default', $decoratedIterator->getArgument(4));
        static::assertSame(['*.twig'], $decoratedIterator->getArgument(5));
    }

    public function testLeavesTemplateIteratorSubclassUntouched(): void
    {
        $container = new ContainerBuilder();
        $innerId = TemplateIterator::class . '.inner';
        $innerReference = new Reference($innerId);

        $container->setDefinition($innerId, new Definition(SymfonyTemplateIterator::class, [
            new Reference('kernel'),
        ]));
        $subclassDefinition = new Definition(TemplateIteratorCompilerPassSubclass::class, [
            $innerReference,
            [],
            [],
        ]);
        $container->setDefinition(TemplateIterator::class, $subclassDefinition);

        (new TemplateIteratorCompilerPass())->process($container);

        static::assertSame($innerReference, $subclassDefinition->getArgument(0));
        static::assertCount(3, $subclassDefinition->getArguments());
    }

    public function testHandlesSymfonyTemplateIteratorWithDefaultOptionalArguments(): void
    {
        $container = new ContainerBuilder();
        $innerId = TemplateIterator::class . '.inner';

        $container->setDefinition($innerId, new Definition(SymfonyTemplateIterator::class, [
            new Reference('kernel'),
        ]));
        $iteratorDefinition = new Definition(TemplateIterator::class, [
            new Reference($innerId),
            [],
            [],
        ]);
        $container->setDefinition(TemplateIterator::class, $iteratorDefinition);

        (new TemplateIteratorCompilerPass())->process($container);

        static::assertNull($iteratorDefinition->getArgument(0));
        static::assertSame([], $iteratorDefinition->getArgument(3));
        static::assertNull($iteratorDefinition->getArgument(4));
        static::assertSame([], $iteratorDefinition->getArgument(5));
    }
}

/**
 * @internal
 */
class TemplateIteratorCompilerPassSubclass extends TemplateIterator
{
}
