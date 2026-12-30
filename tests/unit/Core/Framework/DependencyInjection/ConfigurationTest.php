<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\DependencyInjection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\DependencyInjection\Configuration;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\BooleanNodeDefinition;
use Symfony\Component\Config\Definition\Builder\IntegerNodeDefinition;
use Symfony\Component\Config\Definition\Builder\ScalarNodeDefinition;
use Symfony\Component\Config\Definition\Builder\StringNodeDefinition;
use Symfony\Component\Config\Definition\Builder\VariableNodeDefinition;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Yaml\Yaml;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Configuration::class)]
class ConfigurationTest extends TestCase
{
    public function testIndexingBatchSizeDefaultsTo500(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [['dal' => []]]);

        static::assertSame(500, $config['dal']['indexing_batch_size']);
        static::assertSame(125, $config['dal']['batch_size']);
    }

    public function testIndexingBatchSizeCanBeOverridden(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [['dal' => ['indexing_batch_size' => 50]]]);

        static::assertSame(50, $config['dal']['indexing_batch_size']);
    }

    #[TestWith([0])]
    #[TestWith([-1])]
    #[TestWith([1.5])]
    #[TestWith(['invalid'])]
    public function testIndexingBatchSizeMustBeAPositiveInteger(mixed $value): void
    {
        static::expectException(InvalidConfigurationException::class);

        (new Processor())->processConfiguration(new Configuration(), [['dal' => ['indexing_batch_size' => $value]]]);
    }

    public function testGetConfigTreeBuilder(): void
    {
        $configuration = new Configuration();
        $tree = $configuration->getConfigTreeBuilder();

        static::assertSame('shopware', $tree->buildTree()->getName());
    }

    public function testDalValidationIgnoresNoTablesByDefault(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [['dal' => []]]);

        static::assertSame([], $config['dal']['validation']['ignored_tables']);
    }

    public function testDalValidationIgnoredTablesAreMergedAcrossConfigs(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [
            ['dal' => ['validation' => ['ignored_tables' => []]]],
            ['dal' => ['validation' => ['ignored_tables' => ['custom_log']]]],
            ['dal' => ['validation' => ['ignored_tables' => ['custom_sync_state']]]],
        ]);

        static::assertSame(['custom_log', 'custom_sync_state'], $config['dal']['validation']['ignored_tables']);
    }

    public function testProjectIgnoredTablesAreAddedToTheCoreIgnoredTables(): void
    {
        $coreConfig = Yaml::parseFile(__DIR__ . '/../../../../../src/Core/Framework/Resources/config/packages/shopware.yaml')['shopware'];
        $coreIgnoredTables = $coreConfig['dal']['validation']['ignored_tables'];

        $config = (new Processor())->processConfiguration(new Configuration(), [
            ['dal' => ['validation' => $coreConfig['dal']['validation']]],
            ['dal' => ['validation' => ['ignored_tables' => ['custom_log']]]],
        ]);

        static::assertContains('migration', $coreIgnoredTables);
        static::assertSame([...$coreIgnoredTables, 'custom_log'], $config['dal']['validation']['ignored_tables']);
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

    public function testUserRecoveryIsEnabledByDefaultAndCanBeDisabled(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [['api' => []]]);

        static::assertTrue($config['api']['user_recovery']['enabled']);

        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'api' => ['user_recovery' => ['enabled' => false]],
        ]]);

        static::assertFalse($config['api']['user_recovery']['enabled']);
    }

    public function testTheMcpEndpointsServeTheStatelessEraByDefault(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[]]);

        static::assertSame(['admin' => 'auto', 'store_api' => 'auto'], $config['mcp']['protocol_era']);
    }

    public function testTheMcpEndpointsCanOptOutOfTheStatelessEraPerEndpoint(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'mcp' => ['protocol_era' => ['admin' => 'legacy']],
        ]]);

        static::assertSame(['admin' => 'legacy', 'store_api' => 'auto'], $config['mcp']['protocol_era']);
    }

    public function testTheMcpProtocolEraRejectsUnknownValues(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        (new Processor())->processConfiguration(new Configuration(), [[
            'mcp' => ['protocol_era' => ['admin' => 'stateless']],
        ]]);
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

    public function testFeatureCanDeclareItsParentMajor(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [[
            'feature' => [
                'flags' => [
                    ['name' => 'v6.8.0.0'],
                    ['name' => 'JSON_LD_DATA', 'major' => 'v6.8.0.0'],
                ],
            ],
        ]]);

        static::assertArrayNotHasKey('major', $config['feature']['flags']['v6.8.0.0']);
        static::assertSame('v6.8.0.0', $config['feature']['flags']['JSON_LD_DATA']['major']);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testFeatureRejectsBooleanMajor(bool $major): void
    {
        static::expectException(InvalidConfigurationException::class);

        (new Processor())->processConfiguration(new Configuration(), [[
            'feature' => [
                'flags' => [
                    ['name' => 'FEATURE_NEXT_123', 'major' => $major],
                ],
            ],
        ]]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidParentMajorDataProvider(): iterable
    {
        yield 'incomplete version' => ['v6.8.0'];
        yield 'patch version' => ['v6.8.1.0'];
        yield 'environment variable name' => ['V6_8_0_0'];
        yield 'trailing newline' => ["v6.8.0.0\n"];
    }

    #[DataProvider('invalidParentMajorDataProvider')]
    public function testFeatureRejectsInvalidParentMajor(string $major): void
    {
        static::expectException(InvalidConfigurationException::class);

        (new Processor())->processConfiguration(new Configuration(), [[
            'feature' => [
                'flags' => [
                    ['name' => 'JSON_LD_DATA', 'major' => $major],
                ],
            ],
        ]]);
    }

    public function testFeatureCannotBeItsOwnParentMajor(): void
    {
        static::expectException(InvalidConfigurationException::class);

        (new Processor())->processConfiguration(new Configuration(), [[
            'feature' => [
                'flags' => [
                    ['name' => 'v6.8.0.0', 'major' => 'v6.8.0.0'],
                ],
            ],
        ]]);
    }

    public function testMajorVersionFlagCannotBeAnotherMajorSubFeature(): void
    {
        static::expectException(InvalidConfigurationException::class);

        (new Processor())->processConfiguration(new Configuration(), [[
            'feature' => [
                'flags' => [
                    ['name' => 'v6.9.0.0', 'major' => 'v6.8.0.0'],
                ],
            ],
        ]]);
    }

    public function testCdnPathCacheBusterDefaultsToTrue(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [['cdn' => []]]);

        static::assertTrue($config['cdn']['path_cache_buster']);
    }

    public function testProductDocumentSettingsHaveDefaults(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [['product_documents' => []]]);

        // the core list lives in shopware.yaml, like filesystem.allowed_extensions
        static::assertSame([
            'allowed_extensions' => [],
            'max_file_size' => 20 * 1024 * 1024,
        ], $config['product_documents']);
    }

    public function testAShopReplacesTheProductDocumentSettings(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [
            ['product_documents' => ['allowed_extensions' => ['pdf', 'docx', 'jpg', 'jpeg', 'png'], 'max_file_size' => 20 * 1024 * 1024]],
            ['product_documents' => ['allowed_extensions' => ['pdf'], 'max_file_size' => 5 * 1024 * 1024]],
        ]);

        static::assertSame([
            'allowed_extensions' => ['pdf'],
            'max_file_size' => 5 * 1024 * 1024,
        ], $config['product_documents']);
    }

    public function testTheLargestProductDocumentFileAcceptsAUnit(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [['product_documents' => ['max_file_size' => '5M']]]);

        static::assertSame(5 * 1024 * 1024, $config['product_documents']['max_file_size']);
    }

    public function testTheLargestProductDocumentFileMustBePositive(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        (new Processor())->processConfiguration(new Configuration(), [['product_documents' => ['max_file_size' => '0']]]);
    }

    public function testTranslationConfigTreeNode(): void
    {
        $configuration = new Configuration();

        $rootNode = $configuration->getConfigTreeBuilder()->getRootNode();

        static::assertInstanceOf(ArrayNodeDefinition::class, $rootNode);
        $nodes = $rootNode->getChildNodeDefinitions();

        static::assertArrayHasKey('translation', $nodes);
        $node = $nodes['translation'];
        static::assertInstanceOf(ArrayNodeDefinition::class, $node);

        $children = $node->getChildNodeDefinitions();
        static::assertInstanceOf(ScalarNodeDefinition::class, $children['repository_url']);
        static::assertInstanceOf(ScalarNodeDefinition::class, $children['metadata_url']);
        static::assertInstanceOf(ArrayNodeDefinition::class, $children['plugins']);
        static::assertInstanceOf(ArrayNodeDefinition::class, $children['excluded_locales']);
        static::assertInstanceOf(ArrayNodeDefinition::class, $children['plugin_mapping']);
        static::assertInstanceOf(ArrayNodeDefinition::class, $children['languages']);
        static::assertInstanceOf(BooleanNodeDefinition::class, $children['use_local_filesystem']);
        static::assertInstanceOf(ArrayNodeDefinition::class, $children['scheduled_task']);
        static::assertInstanceOf(BooleanNodeDefinition::class, $children['scheduled_task']->getChildNodeDefinitions()['enabled']);
    }

    public function testTranslationConfigRejectsInvalidListType(): void
    {
        $configuration = new Configuration();

        $this->expectExceptionObject(new InvalidConfigurationException(
            'Invalid type for path "shopware.translation.languages". Expected "array", but got "string"'
        ));

        (new Processor())->processConfiguration($configuration, [
            [
                'translation' => [
                    'languages' => 'foo',
                ],
            ],
        ]);
    }

    #[DataProvider('validNoVarySearchProvider')]
    public function testNoVarySearchConfigTreeNode(string $value): void
    {
        $config = $this->processNoVarySearch($value);

        static::assertSame($value, $config['http_cache']['policies']['my_policy']['headers']['no_vary_search']);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function validNoVarySearchProvider(): iterable
    {
        yield 'key order' => ['key-order'];
        yield 'params list' => ['key-order, params=("utm_source" "gclid")'];
        yield 'all params with except' => ['params, except=("q")'];
    }

    public function testNoVarySearchDefaultsToNull(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [
            [
                'http_cache' => [
                    'policies' => [
                        'my_policy' => ['headers' => ['cache_control' => ['public' => true]]],
                    ],
                ],
            ],
        ]);

        static::assertNull($config['http_cache']['policies']['my_policy']['headers']['no_vary_search']);
    }

    #[DataProvider('invalidNoVarySearchProvider')]
    public function testNoVarySearchConfigRejectsInvalidValues(string $value, string $given): void
    {
        $this->expectExceptionObject(new InvalidConfigurationException(\sprintf(
            'Invalid configuration for path "shopware.http_cache.policies.my_policy.headers.no_vary_search": '
            . 'The "no_vary_search" option must be a single line of printable ASCII, %s given.',
            $given
        )));

        $this->processNoVarySearch($value);
    }

    /**
     * @return iterable<string, array{0: mixed, 1: string}>
     */
    public static function invalidNoVarySearchProvider(): iterable
    {
        // a header value must never be able to smuggle a second header
        yield 'header injection via CRLF' => ["key-order\r\nX-Injected: 1", '"key-order\r\nX-Injected: 1"'];
        yield 'newline' => ["key-order\n", '"key-order\n"'];
        yield 'empty string' => ['', '""'];
    }

    public function testTranslationConfigDefaultsToNull(): void
    {
        $configuration = new Configuration();

        $config = (new Processor())->processConfiguration($configuration, []);

        static::assertSame([
            'repository_url' => null,
            'metadata_url' => null,
            'archive_manifest_url' => null,
            'archive_packages_url' => null,
            'package_files_url' => null,
            'enforce_release_package' => false,
            'community_translations_url' => null,
            'documentation_url_snippet_key' => null,
            'completeness_threshold' => null,
            'plugins' => null,
            'excluded_locales' => null,
            'pseudo_locales' => null,
            'plugin_mapping' => null,
            'languages' => null,
            'use_local_filesystem' => false,
            'scheduled_task' => [
                'enabled' => true,
            ],
        ], $config['translation']);
    }

    public function testTranslationConfigListOverrideReplacesPreviousValue(): void
    {
        $configuration = new Configuration();

        $config = (new Processor())->processConfiguration($configuration, [
            [
                'translation' => [
                    'plugins' => ['PluginA', 'PluginB'],
                    'excluded_locales' => ['de-DE'],
                ],
            ],
            [
                'translation' => [
                    'plugins' => ['PluginC'],
                    'excluded_locales' => [],
                ],
            ],
        ]);

        static::assertSame(['PluginC'], $config['translation']['plugins']);
        static::assertSame([], $config['translation']['excluded_locales']);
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
        static::assertInstanceOf(StringNodeDefinition::class, $node);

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

    public function testHtmlSanitizerNamedKeysGiveTheSameResultAsLists(): void
    {
        $listConfig = ['html_sanitizer' => [
            'sets' => [[
                'name' => 'basic',
                'tags' => ['a'],
                'options' => [
                    ['key' => 'Attr.EnableID', 'value' => true],
                    ['key' => 'Attr.AllowedRel', 'values' => ['nofollow']],
                ],
            ]],
            'fields' => [['name' => 'snippet.value', 'sets' => ['basic']]],
        ]];
        $namedKeysConfig = ['html_sanitizer' => [
            'sets' => ['basic' => [
                'tags' => ['a'],
                'options' => [
                    'Attr.EnableID' => ['value' => true],
                    'Attr.AllowedRel' => ['values' => ['nofollow']],
                ],
            ]],
            'fields' => ['snippet.value' => ['sets' => ['basic']]],
        ]];

        $namedKeysResult = (new Processor())->processConfiguration(new Configuration(), [$namedKeysConfig])['html_sanitizer'];

        static::assertSame(
            (new Processor())->processConfiguration(new Configuration(), [$listConfig])['html_sanitizer'],
            $namedKeysResult
        );
        static::assertSame(
            ['Attr.EnableID' => true, 'Attr.AllowedRel' => ['values' => ['nofollow']]],
            $namedKeysResult['sets']['basic']['options']
        );
    }

    /**
     * @param array<int|string, array<string, mixed>> $first
     * @param array<int|string, array<string, mixed>> $second
     */
    #[DataProvider('htmlSanitizerOptionOverrideProvider')]
    public function testHtmlSanitizerOptionCanBeOverriddenInBothForms(array $first, array $second): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [
            ['html_sanitizer' => ['sets' => ['basic' => ['options' => $first]]]],
            ['html_sanitizer' => ['sets' => [['name' => 'basic', 'options' => $second]]]],
        ]);

        static::assertSame(['Attr.EnableID' => false], $config['html_sanitizer']['sets']['basic']['options']);
    }

    public static function htmlSanitizerOptionOverrideProvider(): \Generator
    {
        yield 'list overrides named key' => [
            ['Attr.EnableID' => ['value' => true]],
            [['key' => 'Attr.EnableID', 'value' => false]],
        ];
        yield 'named key overrides list' => [
            [['key' => 'Attr.EnableID', 'value' => true]],
            ['Attr.EnableID' => ['value' => false]],
        ];
        yield 'named key overrides named key' => [
            ['Attr.EnableID' => ['value' => true]],
            ['Attr.EnableID' => ['value' => false]],
        ];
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

        static::assertArrayHasKey('', $nodes);
        static::assertInstanceOf(ArrayNodeDefinition::class, $nodes['']);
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

    public function testProductAllowedTypesNode(): void
    {
        $configuration = new Configuration();

        $rootNode = $configuration->getConfigTreeBuilder()->getRootNode();

        static::assertInstanceOf(ArrayNodeDefinition::class, $rootNode);
        $nodes = $rootNode->getChildNodeDefinitions();

        static::assertArrayHasKey('product', $nodes);
        static::assertInstanceOf(ArrayNodeDefinition::class, $searchNode = $nodes['product']);

        $nodes = $searchNode->getChildNodeDefinitions();

        static::assertArrayHasKey('allowed_types', $nodes);
        static::assertInstanceOf(ArrayNodeDefinition::class, $nodes['allowed_types']);

        static::assertArrayHasKey('search_keyword', $nodes);
        static::assertInstanceOf(ArrayNodeDefinition::class, $nodes['search_keyword']);

        $nodes = $nodes['search_keyword']->getChildNodeDefinitions();

        static::assertArrayHasKey('relevant_keyword_count', $nodes);
        static::assertInstanceOf(IntegerNodeDefinition::class, $nodes['relevant_keyword_count']);
    }

    public function testWebhookDoesNotAcceptNetworkPolicy(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        (new Processor())->processConfiguration(new Configuration(), [
            [
                'webhook' => [
                    'allow_unencrypted_traffic' => true,
                ],
            ],
        ]);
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

    public function testAppSystemNetworkPolicyRejectsInvalidAllowedIpAddress(): void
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

    public function testFilesystemVisibilityOverrideKeepsConfiguredAdapter(): void
    {
        $configuration = new Configuration();

        $config = (new Processor())->processConfiguration($configuration, [
            [
                'filesystem' => [
                    'public' => [
                        'type' => 'local',
                        'visibility' => 'public',
                        'config' => [
                            'root' => '%kernel.project_dir%/public',
                        ],
                    ],
                ],
            ],
            [
                'filesystem' => [
                    'public' => [
                        'visibility' => 'private',
                    ],
                ],
            ],
        ]);

        static::assertSame('local', $config['filesystem']['public']['type']);
        static::assertSame('private', $config['filesystem']['public']['visibility']);
        static::assertSame(['root' => '%kernel.project_dir%/public'], $config['filesystem']['public']['config']);
    }

    public function testRemoteThumbnailFallbackSizesDefaultToEmptyList(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [
            [
                'media' => [
                    'remote_thumbnails' => [],
                ],
            ],
        ]);

        static::assertSame([], $config['media']['remote_thumbnails']['fallback_sizes']);
    }

    public function testRemoteThumbnailFallbackSizesRetainsValidEntry(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [
            [
                'media' => [
                    'remote_thumbnails' => [
                        'fallback_sizes' => [
                            ['width' => 100, 'height' => 200],
                        ],
                    ],
                ],
            ],
        ]);

        static::assertSame([['width' => 100, 'height' => 200]], $config['media']['remote_thumbnails']['fallback_sizes']);
    }

    public function testRemoteThumbnailFallbackSizesReplacesPreviousList(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [
            [
                'media' => [
                    'remote_thumbnails' => [
                        'fallback_sizes' => [
                            ['width' => 100, 'height' => 200],
                        ],
                    ],
                ],
            ],
            [
                'media' => [
                    'remote_thumbnails' => [
                        'fallback_sizes' => [
                            ['width' => 300, 'height' => 400],
                        ],
                    ],
                ],
            ],
        ]);

        static::assertSame([['width' => 300, 'height' => 400]], $config['media']['remote_thumbnails']['fallback_sizes']);
    }

    /**
     * @param array{width: int, height: int} $fallbackSize
     */
    #[DataProvider('invalidRemoteThumbnailFallbackSizes')]
    public function testRemoteThumbnailFallbackSizesRejectNonPositiveDimensions(array $fallbackSize, string $path, int $value): void
    {
        $this->expectExceptionObject(new InvalidConfigurationException(
            \sprintf('The value %d is too small for path "%s". Should be greater than or equal to 1', $value, $path)
        ));

        (new Processor())->processConfiguration(new Configuration(), [
            [
                'media' => [
                    'remote_thumbnails' => [
                        'fallback_sizes' => [$fallbackSize],
                    ],
                ],
            ],
        ]);
    }

    /**
     * @return \Generator<string, array{fallbackSize: array{width: int, height: int}, path: string, value: int}>
     */
    public static function invalidRemoteThumbnailFallbackSizes(): \Generator
    {
        yield 'zero width' => [
            'fallbackSize' => ['width' => 0, 'height' => 100],
            'path' => 'shopware.media.remote_thumbnails.fallback_sizes.0.width',
            'value' => 0,
        ];

        yield 'negative height' => [
            'fallbackSize' => ['width' => 100, 'height' => -1],
            'path' => 'shopware.media.remote_thumbnails.fallback_sizes.0.height',
            'value' => -1,
        ];
    }

    public function testFilesystemAdapterConfigOverrideReplacesPreviousAdapterConfig(): void
    {
        $configuration = new Configuration();

        $config = (new Processor())->processConfiguration($configuration, [
            [
                'filesystem' => [
                    'public' => [
                        'type' => 'local',
                        'visibility' => 'public',
                        'config' => [
                            'root' => '%kernel.project_dir%/public',
                        ],
                    ],
                ],
            ],
            [
                'filesystem' => [
                    'public' => [
                        'type' => 'amazon-s3',
                        'config' => [
                            'bucket' => 'test',
                            'region' => 'eu-central-1',
                        ],
                    ],
                ],
            ],
        ]);

        static::assertSame('amazon-s3', $config['filesystem']['public']['type']);
        static::assertSame('public', $config['filesystem']['public']['visibility']);
        static::assertSame(['bucket' => 'test', 'region' => 'eu-central-1'], $config['filesystem']['public']['config']);
    }

    public function testInheritingFilesystemNullOverrideRemovesPreviousConfig(): void
    {
        $configuration = new Configuration();

        $config = (new Processor())->processConfiguration($configuration, [
            [
                'filesystem' => [
                    'public' => $this->createS3FilesystemConfig('public'),
                    'theme' => $this->createS3FilesystemConfig('theme'),
                    'asset' => $this->createS3FilesystemConfig('asset'),
                    'sitemap' => $this->createS3FilesystemConfig('sitemap'),
                ],
            ],
            [
                'filesystem' => [
                    'public' => [
                        'type' => 'local',
                        'config' => [
                            'root' => '%kernel.project_dir%/public',
                        ],
                    ],
                    'theme' => null,
                    'asset' => null,
                    'sitemap' => null,
                ],
            ],
        ]);

        static::assertSame('local', $config['filesystem']['public']['type']);
        static::assertSame(['root' => '%kernel.project_dir%/public'], $config['filesystem']['public']['config']);

        static::assertArrayNotHasKey('theme', $config['filesystem']);
        static::assertArrayNotHasKey('asset', $config['filesystem']);
        static::assertArrayNotHasKey('sitemap', $config['filesystem']);
    }

    public function testValidSystemConfigKeys(): void
    {
        $configuration = new Configuration();
        $salesChannelId = Uuid::randomHex();

        $systemConfigs = (new Processor())->processConfiguration($configuration, [
            'shopware' => [
                'system_config' => [
                    'default' => [
                        'core.listing.allowBuyInListing' => true,
                    ],
                    $salesChannelId => [
                        'core.listing.allowBuyInListing' => false,
                    ],
                ],
            ],
        ]);

        static::assertTrue($systemConfigs['system_config']['default']['core.listing.allowBuyInListing']);
        static::assertFalse($systemConfigs['system_config'][$salesChannelId]['core.listing.allowBuyInListing']);
    }

    public function testEmptyArraySystemConfigValue(): void
    {
        $configuration = new Configuration();
        $salesChannelId = Uuid::randomHex();

        $config = (new Processor())->processConfiguration($configuration, [
            'shopware' => [
                'system_config' => [
                    'default' => ['foo.ids' => ['global-id']],
                    $salesChannelId => ['foo.ids' => []],
                ],
            ],
        ]);

        static::assertSame(['global-id'], $config['system_config']['default']['foo.ids']);
        static::assertSame([], $config['system_config'][$salesChannelId]['foo.ids']);
    }

    public function testInvalidSystemConfigKeys(): void
    {
        $this->expectExceptionObject(new InvalidConfigurationException('Invalid configuration for path "shopware.system_config": Key must be "default" or a valid UUID'));

        $configuration = new Configuration();

        (new Processor())->processConfiguration($configuration, [
            'shopware' => [
                'system_config' => [
                    'default' => [
                        'core.listing.allowBuyInListing' => true,
                    ],
                    'foobar' => [
                        'core.listing.allowBuyInListing' => false,
                    ],
                ],
            ],
        ]);
    }

    public function testTelemetryAddAllowedValuesUnionsAcrossSources(): void
    {
        $label = $this->processTelemetryLabel(
            ['add_allowed_values' => ['core_a', 'core_b', 'other']],
            ['add_allowed_values' => ['plugin_a', 'core_b']],
        );

        static::assertSame(['core_a', 'core_b', 'other', 'plugin_a'], $label['add_allowed_values']);
        static::assertSame([], $label['allowed_values'] ?? []);
    }

    public function testTelemetryAllowedValuesReplacesAndDiscardsContributions(): void
    {
        $label = $this->processTelemetryLabel(
            ['add_allowed_values' => ['core_a', 'core_b']],
            ['add_allowed_values' => ['plugin_a']],
            ['allowed_values' => ['project_a', 'other']],
        );

        static::assertSame(['project_a', 'other'], $label['allowed_values']);
        static::assertSame([], $label['add_allowed_values']);
    }

    public function testTelemetryLaterAllowedValuesWins(): void
    {
        $label = $this->processTelemetryLabel(
            ['allowed_values' => ['first']],
            ['allowed_values' => ['second']],
        );

        static::assertSame(['second'], $label['allowed_values']);
    }

    public function testTelemetryContributionsAfterLockAreStillDiscarded(): void
    {
        $label = $this->processTelemetryLabel(
            ['allowed_values' => ['base']],
            ['add_allowed_values' => ['plugin_a']],
        );

        static::assertSame(['base'], $label['allowed_values']);
        static::assertSame([], $label['add_allowed_values']);
    }

    public function testTelemetryOpenLabelKeepsContributionsVisible(): void
    {
        // no base list to extend on an open label: the contributions are inert at runtime,
        // but stay in the processed config so debug:config shows what a source tried to add
        $label = $this->processTelemetryLabel(
            ['policy' => 'open'],
            ['add_allowed_values' => ['plugin_a']],
        );

        static::assertSame('open', $label['policy']);
        static::assertSame(['plugin_a'], $label['add_allowed_values']);
        static::assertSame([], $label['allowed_values'] ?? []);
    }

    public function testTelemetryOpenLabelLockIsLegal(): void
    {
        $label = $this->processTelemetryLabel(
            ['policy' => 'open'],
            ['add_allowed_values' => ['plugin_a']],
            ['allowed_values' => ['product', 'other']],
        );

        static::assertSame('open', $label['policy']);
        // folding mechanism is still applied, even though open policy ignores bounding afterwards
        static::assertSame(['product', 'other'], $label['allowed_values']);
        static::assertSame([], $label['add_allowed_values']);
    }

    public function testTelemetryLaterSourcePolicyOverrideBoundsAnOpenLabel(): void
    {
        // bounding an open label is an explicit policy override: `policy` is last-source-wins,
        // so project config can turn a shipped open label into a bounded one
        $label = $this->processTelemetryLabel(
            ['policy' => 'open'],
            ['policy' => 'replace', 'allowed_values' => ['product', 'other']],
        );

        static::assertSame('replace', $label['policy']);
        static::assertSame(['product', 'other'], $label['allowed_values']);
    }

    public function testTelemetryLabelRejectsMissingValuesAndPolicy(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->processTelemetryLabel([]);
    }

    public function testTelemetryMappingsMergePerKey(): void
    {
        $config = (new Processor())->processConfiguration(new Configuration(), [
            [
                'telemetry' => [
                    'metrics' => [
                        'mappings' => [
                            'entity_group' => ['swag_blog_*' => 'blog', 'swag_shared' => 'core_value'],
                        ],
                    ],
                ],
            ],
            [
                'telemetry' => [
                    'metrics' => [
                        'mappings' => [
                            'entity_group' => ['swag_shared' => 'project_value'],
                            'swag_custom' => ['foo' => 'bar'],
                        ],
                    ],
                ],
            ],
        ]);

        $mappings = $config['telemetry']['metrics']['mappings'];
        static::assertSame('blog', $mappings['entity_group']['swag_blog_*']);
        static::assertSame('project_value', $mappings['entity_group']['swag_shared']);
        static::assertSame(['foo' => 'bar'], $mappings['swag_custom']);
    }

    public function testTelemetryMappingKeysAreNotNormalized(): void
    {
        // route names and action segments carry dashes, message keys carry backslashes; the default
        // config-tree key normalization (`-` → `_`) would silently break every such lookup at runtime
        $config = (new Processor())->processConfiguration(new Configuration(), [
            [
                'telemetry' => [
                    'metrics' => [
                        'mappings' => [
                            'route_domain' => ['store-api.product*' => 'product', 'frontend.checkout.line-item*' => 'cart'],
                            'action_domain' => ['import-export' => 'import-export'],
                            'message_group' => ['Swag\\Blog\\Message\\*' => 'blog'],
                            'swag-paypal_refund_kind' => ['refund-full' => 'full'],
                        ],
                    ],
                ],
            ],
        ]);

        static::assertSame([
            'route_domain' => ['store-api.product*' => 'product', 'frontend.checkout.line-item*' => 'cart'],
            'action_domain' => ['import-export' => 'import-export'],
            'message_group' => ['Swag\\Blog\\Message\\*' => 'blog'],
            'swag-paypal_refund_kind' => ['refund-full' => 'full'],
        ], $config['telemetry']['metrics']['mappings']);
    }

    #[DataProvider('nonStringTelemetryMappingValues')]
    public function testTelemetryMappingRejectsNonStringValues(mixed $value): void
    {
        try {
            (new Processor())->processConfiguration(new Configuration(), [
                ['telemetry' => ['metrics' => ['mappings' => ['entity_group' => ['swag_blog_*' => $value]]]]],
            ]);
            static::fail('Expected a non-string mapping value to be rejected');
        } catch (InvalidConfigurationException $e) {
            static::assertStringContainsString('Telemetry label mapping values must be strings', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function nonStringTelemetryMappingValues(): iterable
    {
        yield 'integer' => [1];
        yield 'float' => [1.5];
        yield 'boolean' => [true];
        yield 'null' => [null];
    }

    /**
     * Each argument is one config source (framework, plugin, project, ...) for the same label,
     * merged in argument order.
     *
     * @param array<string, mixed> ...$labelSources
     *
     * @return array<string, mixed> the processed configuration of that label
     */
    private function processTelemetryLabel(array ...$labelSources): array
    {
        $sources = [];
        foreach ($labelSources as $labelSource) {
            $sources[] = [
                'telemetry' => [
                    'metrics' => [
                        'definitions' => [
                            'test.metric' => [
                                'type' => 'counter',
                                'labels' => ['test_label' => $labelSource],
                            ],
                        ],
                    ],
                ],
            ];
        }

        $config = (new Processor())->processConfiguration(new Configuration(), $sources);

        return $config['telemetry']['metrics']['definitions']['test.metric']['labels']['test_label'];
    }

    /**
     * @param mixed $value
     *
     * @return array<string, mixed>
     */
    private function processNoVarySearch($value): array
    {
        return (new Processor())->processConfiguration(new Configuration(), [
            [
                'http_cache' => [
                    'policies' => [
                        'my_policy' => [
                            'headers' => [
                                'cache_control' => ['public' => true],
                                'no_vary_search' => $value,
                            ],
                        ],
                    ],
                ],
            ],
        ]);
    }

    /**
     * @return array{type: string, url: string, visibility: string, config: array{bucket: string, region: string, root: string, endpoint: string, use_path_style_endpoint: bool}}
     */
    private function createS3FilesystemConfig(string $bucket): array
    {
        return [
            'type' => 'amazon-s3',
            'url' => 'https://cdn.example.test/' . $bucket,
            'visibility' => 'private',
            'config' => [
                'bucket' => $bucket,
                'region' => 'eu-central-1',
                'root' => 'asdf',
                'endpoint' => 'localhost/public',
                'use_path_style_endpoint' => true,
            ],
        ];
    }
}
