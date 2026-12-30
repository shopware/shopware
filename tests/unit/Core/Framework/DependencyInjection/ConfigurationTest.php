<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DependencyInjection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DependencyInjection\Configuration;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\BooleanNodeDefinition;
use Symfony\Component\Config\Definition\Builder\IntegerNodeDefinition;
use Symfony\Component\Config\Definition\Builder\ScalarNodeDefinition;
use Symfony\Component\Config\Definition\Builder\VariableNodeDefinition;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

/**
 * @internal
 */
#[CoversClass(Configuration::class)]
class ConfigurationTest extends TestCase
{
    public function testGetConfigTreeBuilder(): void
    {
        $configuration = new Configuration();
        $tree = $configuration->getConfigTreeBuilder();

        static::assertSame('shopware', $tree->buildTree()->getName());
    }

    public function testProjectSystemConfigDefaultsAreMergedWithTheCoreDefaults(): void
    {
        $coreConfig = ['system_config' => ['default' => [
            'core.store.apiUri' => 'https://api.shopware.com',
            'core.listing.allowBuyInListing' => true,
        ]]];
        $projectConfig = ['system_config' => ['default' => [
            'core.store.apiUri' => 'https://store.example.com',
            'core.basicInformation.email' => 'shop@example.com',
        ]]];

        $config = (new Processor())->processConfiguration(new Configuration(), [$coreConfig, $projectConfig]);

        static::assertSame([
            'core.store.apiUri' => 'https://store.example.com',
            'core.listing.allowBuyInListing' => true,
            'core.basicInformation.email' => 'shop@example.com',
        ], $config['system_config']['default']);
    }

    public function testFeatureToggleConfigTreeNode(): void
    {
        $configuration = new Configuration();

        $rootNode = $configuration->getConfigTreeBuilder()->getRootNode();

        static::assertInstanceOf(ArrayNodeDefinition::class, $rootNode);
        $nodes = $rootNode->getChildNodeDefinitions();

        static::assertArrayHasKey('feature_toggle', $nodes);
        $node = $nodes['feature_toggle'];
        static::assertInstanceOf(ArrayNodeDefinition::class, $node);

        $nodes = $node->getChildNodeDefinitions();

        static::assertArrayHasKey('enable', $nodes);
        $node = $nodes['enable'];
        static::assertInstanceOf(BooleanNodeDefinition::class, $node);
    }

    public function testFeatureConfigTreeNode(): void
    {
        $configuration = new Configuration();

        $rootNode = $configuration->getConfigTreeBuilder()->getRootNode();

        static::assertInstanceOf(ArrayNodeDefinition::class, $rootNode);
        $nodes = $rootNode->getChildNodeDefinitions();

        static::assertArrayHasKey('feature', $nodes);
        $node = $nodes['feature'];
        static::assertInstanceOf(ArrayNodeDefinition::class, $node);

        $nodes = $node->getChildNodeDefinitions();

        static::assertArrayHasKey('flags', $nodes);
        $node = $nodes['flags'];
        static::assertInstanceOf(ArrayNodeDefinition::class, $node);

        $node = array_values($node->getChildNodeDefinitions())[0];
        static::assertInstanceOf(ArrayNodeDefinition::class, $node);
        $nodes = $node->getChildNodeDefinitions();

        static::assertArrayHasKey('name', $nodes);
        $node = $nodes['name'];
        static::assertInstanceOf(ScalarNodeDefinition::class, $node);

        static::assertArrayHasKey('description', $nodes);
        $node = $nodes['description'];
        static::assertInstanceOf(ScalarNodeDefinition::class, $node);

        static::assertArrayHasKey('major', $nodes);
        $node = $nodes['major'];
        static::assertInstanceOf(BooleanNodeDefinition::class, $node);

        static::assertArrayHasKey('toggleable', $nodes);
        $node = $nodes['toggleable'];
        static::assertInstanceOf(BooleanNodeDefinition::class, $node);

        static::assertArrayHasKey('default', $nodes);
        $node = $nodes['default'];
        static::assertInstanceOf(BooleanNodeDefinition::class, $node);
    }

    public function testHtmlSanitizerConfigTreeNode(): void
    {
        $configuration = new Configuration();

        $rootNode = $configuration->getConfigTreeBuilder()->getRootNode();

        static::assertInstanceOf(ArrayNodeDefinition::class, $rootNode);
        $nodes = $rootNode->getChildNodeDefinitions();

        static::assertArrayHasKey('html_sanitizer', $nodes);
        $node = $nodes['html_sanitizer'];
        static::assertInstanceOf(ArrayNodeDefinition::class, $node);

        $nodes = $node->getChildNodeDefinitions();

        static::assertInstanceOf(VariableNodeDefinition::class, $nodes['cache_dir']);
        static::assertInstanceOf(ArrayNodeDefinition::class, $nodes['sets']);
        static::assertInstanceOf(ArrayNodeDefinition::class, $nodes['fields']);

        static::assertInstanceOf(ArrayNodeDefinition::class, $setsNodes = $nodes['sets']->getChildNodeDefinitions()['']);
        $setsNodes = $setsNodes->getChildNodeDefinitions();
        static::assertInstanceOf(ScalarNodeDefinition::class, $setsNodes['name']);
        static::assertInstanceOf(ArrayNodeDefinition::class, $setsNodes['tags']);
        static::assertInstanceOf(ArrayNodeDefinition::class, $setsNodes['attributes']);
        static::assertInstanceOf(ArrayNodeDefinition::class, $setsNodes['options']);
        static::assertInstanceOf(ArrayNodeDefinition::class, $setsNodes['custom_attributes']);

        static::assertInstanceOf(ArrayNodeDefinition::class, $customAttributeNodes = $setsNodes['custom_attributes']->getChildNodeDefinitions()['']);
        $customAttributeNodes = $customAttributeNodes->getChildNodeDefinitions();
        static::assertInstanceOf(ArrayNodeDefinition::class, $customAttributeNodes['tags']);
        static::assertInstanceOf(ArrayNodeDefinition::class, $customAttributeNodes['attributes']);

        static::assertInstanceOf(ArrayNodeDefinition::class, $optionsNodes = $setsNodes['options']->getChildNodeDefinitions()['']);
        $optionsNodes = $optionsNodes->getChildNodeDefinitions();
        static::assertInstanceOf(ScalarNodeDefinition::class, $optionsNodes['key']);
        static::assertInstanceOf(ScalarNodeDefinition::class, $optionsNodes['value']);
        static::assertInstanceOf(ArrayNodeDefinition::class, $optionsNodes['values']);

        static::assertInstanceOf(ArrayNodeDefinition::class, $fieldsNodes = $nodes['fields']->getChildNodeDefinitions()['']);
        $fieldsNodes = $fieldsNodes->getChildNodeDefinitions();
        static::assertInstanceOf(ScalarNodeDefinition::class, $fieldsNodes['name']);
        static::assertInstanceOf(ArrayNodeDefinition::class, $fieldsNodes['sets']);
    }

    public function testSearchTreeNode(): void
    {
        $configuration = new Configuration();

        $rootNode = $configuration->getConfigTreeBuilder()->getRootNode();

        static::assertInstanceOf(ArrayNodeDefinition::class, $rootNode);
        $nodes = $rootNode->getChildNodeDefinitions();

        static::assertArrayHasKey('search', $nodes);
        static::assertInstanceOf(ArrayNodeDefinition::class, $searchNode = $nodes['search']);

        $nodes = $searchNode->getChildNodeDefinitions();

        static::assertArrayHasKey('preserved_chars', $nodes);
        static::assertInstanceOf(ArrayNodeDefinition::class, $nodes['preserved_chars']);
    }

    public function testSystemConfigTreeNode(): void
    {
        $configuration = new Configuration();

        $rootNode = $configuration->getConfigTreeBuilder()->getRootNode();

        static::assertInstanceOf(ArrayNodeDefinition::class, $rootNode);
        $nodes = $rootNode->getChildNodeDefinitions();

        static::assertArrayHasKey('system_config', $nodes);
        static::assertInstanceOf(ArrayNodeDefinition::class, $nodes['system_config']);

        $nodes = $nodes['system_config']->getChildNodeDefinitions();

        static::assertArrayHasKey('default', $nodes);
        static::assertInstanceOf(ArrayNodeDefinition::class, $nodes['default']);
    }

    public function testUsageDataSection(): void
    {
        $configuration = new Configuration();

        $rootNode = $configuration->getConfigTreeBuilder()->getRootNode();

        static::assertInstanceOf(ArrayNodeDefinition::class, $rootNode);
        $nodes = $rootNode->getChildNodeDefinitions();

        static::assertArrayHasKey('usage_data', $nodes);
        static::assertInstanceOf(ArrayNodeDefinition::class, $nodes['usage_data']);

        $nodes = $nodes['usage_data']->getChildNodeDefinitions();
        static::assertArrayHasKey('collection_enabled', $nodes);
        static::assertInstanceOf(ScalarNodeDefinition::class, $nodes['collection_enabled']);

        static::assertArrayHasKey('gateway', $nodes);
        static::assertInstanceOf(ArrayNodeDefinition::class, $nodes['gateway']);

        $nodes = $nodes['gateway']->getChildNodeDefinitions();
        static::assertArrayHasKey('dispatch_enabled', $nodes);
        static::assertInstanceOf(ScalarNodeDefinition::class, $nodes['dispatch_enabled']);

        static::assertArrayHasKey('base_uri', $nodes);
        static::assertInstanceOf(ScalarNodeDefinition::class, $nodes['base_uri']);

        static::assertArrayHasKey('batch_size', $nodes);
        static::assertInstanceOf(ScalarNodeDefinition::class, $nodes['batch_size']);
    }

    public function testProductSearchKeywordRelevantKeywordCountNode(): void
    {
        $configuration = new Configuration();

        $rootNode = $configuration->getConfigTreeBuilder()->getRootNode();

        static::assertInstanceOf(ArrayNodeDefinition::class, $rootNode);
        $nodes = $rootNode->getChildNodeDefinitions();

        static::assertArrayHasKey('product', $nodes);
        static::assertInstanceOf(ArrayNodeDefinition::class, $productNode = $nodes['product']);

        $nodes = $productNode->getChildNodeDefinitions();

        static::assertArrayHasKey('search_keyword', $nodes);
        static::assertInstanceOf(ArrayNodeDefinition::class, $nodes['search_keyword']);

        $nodes = $nodes['search_keyword']->getChildNodeDefinitions();

        static::assertArrayHasKey('relevant_keyword_count', $nodes);
        static::assertInstanceOf(IntegerNodeDefinition::class, $nodes['relevant_keyword_count']);
    }

    public function testAppSystemNetworkPolicyDefaultsAreSecure(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), []);

        static::assertTrue($config['app_system']['enable_url_validation']);
        static::assertFalse($config['app_system']['allow_unencrypted_traffic']);
        static::assertSame([], $config['app_system']['allowed_private_ip_addresses']);
    }

    public function testAppSystemNetworkPolicyCanBeConfigured(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [
            [
                'app_system' => [
                    'enable_url_validation' => false,
                    'allow_unencrypted_traffic' => true,
                    'allowed_private_ip_addresses' => ['10.0.0.10', 'fd00::1'],
                ],
            ],
        ]);

        static::assertFalse($config['app_system']['enable_url_validation']);
        static::assertTrue($config['app_system']['allow_unencrypted_traffic']);
        static::assertSame(['10.0.0.10', 'fd00::1'], $config['app_system']['allowed_private_ip_addresses']);
    }

    public function testAppSystemNetworkPolicyRejectsInvalidAllowedPrivateIpAddress(): void
    {
        $this->expectExceptionObject(new InvalidConfigurationException('Invalid configuration for path "shopware.app_system.allowed_private_ip_addresses.0": ""not-an-ip"" is not a valid IP address.'));

        (new Processor())->processConfiguration(new Configuration(), [
            [
                'app_system' => [
                    'allowed_private_ip_addresses' => ['not-an-ip'],
                ],
            ],
        ]);
    }

    public function testMediaAllowedProtocolsDefaultToAllSupportedProtocols(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [['media' => []]]);

        static::assertSame(['http', 'https', 'ftp'], $config['media']['allowed_protocols']);
    }

    public function testMediaAllowedProtocolsRejectUnsupportedProtocol(): void
    {
        $this->expectExceptionObject(new InvalidConfigurationException('The value "gopher" is not allowed for path "shopware.media.allowed_protocols.1". Permissible values: "http", "https", "ftp".'));

        (new Processor())->processConfiguration(new Configuration(), [
            ['media' => ['allowed_protocols' => ['https', 'gopher']]],
        ]);
    }
}
