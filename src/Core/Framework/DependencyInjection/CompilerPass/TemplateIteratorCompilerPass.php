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
        if (!$container->hasDefinition(TemplateIterator::class)) {
            return;
        }

        $templateIterator = $container->getDefinition(TemplateIterator::class);
        $innerReference = $templateIterator->getArgument(0);
        if (!$innerReference instanceof Reference) {
            return;
        }

        $innerId = (string) $innerReference;
        if (!$container->hasDefinition($innerId)) {
            return;
        }

        $innerDefinition = $container->getDefinition($innerId);
        if ($innerDefinition->getClass() !== SymfonyTemplateIterator::class) {
            return;
        }

        $templateIterator->setArgument(0, null);
        $templateIterator->setArgument(3, $innerDefinition->getArgument(1));
        $templateIterator->setArgument(4, $innerDefinition->getArgument(2));
        $templateIterator->setArgument(5, $innerDefinition->getArgument(3));
    }
}
