<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DependencyInjection\CompilerPass;

use Shopware\Core\Framework\Adapter\Twig\TemplateIterator;
use Shopware\Core\Framework\Log\Package;
use Symfony\Bundle\TwigBundle\TemplateIterator as SymfonyTemplateIterator;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Transfers Symfony's Twig template iterator configuration directly to Shopware's
 * {@see TemplateIterator} when no third-party decorator sits in between, so filesystem
 * scanning excludes `node_modules` directories.
 *
 * @internal
 */
#[Package('framework')]
class TemplateIteratorCompilerPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        foreach ($container->getDefinitions() as $definition) {
            if ($definition->getClass() !== TemplateIterator::class) {
                continue;
            }

            $innerReference = $definition->getArguments()[0] ?? null;
            if (!$innerReference instanceof Reference) {
                continue;
            }

            $innerId = (string) $innerReference;
            if (!$container->hasDefinition($innerId)) {
                continue;
            }

            $innerDefinition = $container->getDefinition($innerId);
            if ($innerDefinition->getClass() !== SymfonyTemplateIterator::class) {
                continue;
            }

            $innerArgs = $innerDefinition->getArguments();
            $definition->setArgument(0, null);
            $definition->setArgument(3, $innerArgs[1] ?? []);
            $definition->setArgument(4, $innerArgs[2] ?? null);
            $definition->setArgument(5, $innerArgs[3] ?? []);
        }
    }
}
