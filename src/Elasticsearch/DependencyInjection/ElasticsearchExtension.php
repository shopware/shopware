<?php declare(strict_types=1);

namespace Shopware\Elasticsearch\DependencyInjection;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;

#[Package('framework')]
class ElasticsearchExtension extends Extension implements PrependExtensionInterface
{
    public function prepend(ContainerBuilder $container): void
    {
        $settings = array_column($container->getExtensionConfig($this->getAlias()), 'enabled');
        // Resolve parameter references without registering env placeholders before Symfony merges the extensions.
        $defaults = new ContainerBuilder(clone $container->getParameterBag());
        $setting = $container->hasParameter('elasticsearch.enabled') ? $container->getParameter('elasticsearch.enabled') : end($settings);
        $enabled = $defaults->getParameterBag()->resolveValue($setting) ?? true;
        $indexing = \is_bool($enabled) ? !$enabled : $defaults->resolveEnvPlaceholders($enabled, '%%env(not:%s)%%');

        $container->prependExtensionConfig('shopware', ['product' => ['search_keyword' => ['indexing' => $indexing]]]);
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        $config = $this->processConfiguration($this->getConfiguration($configs, $container), $configs);
        $this->addConfig($container, $this->getAlias(), $config);
    }

    public function getConfiguration(array $config, ContainerBuilder $container): ConfigurationInterface
    {
        return new Configuration();
    }

    private function addConfig(ContainerBuilder $container, string $alias, array $options): void
    {
        foreach ($options as $key => $option) {
            $container->setParameter($alias . '.' . $key, $option);

            if (\is_array($option)) {
                $this->addConfig($container, $alias . '.' . $key, $option);
            }
        }
    }
}
