<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DependencyInjection\CompilerPass;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\TemplateIterator;
use Shopware\Core\Framework\DependencyInjection\CompilerPass\TemplateIteratorCompilerPass;
use Shopware\Core\Framework\Log\Package;
use Symfony\Bundle\TwigBundle\TemplateIterator as SymfonyTemplateIterator;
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
}
