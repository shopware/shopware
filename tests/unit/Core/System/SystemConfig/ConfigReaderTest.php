<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\SystemConfig;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Feature\FeatureException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\UtilException;
use Shopware\Core\System\SystemConfig\SystemConfigException;
use Shopware\Core\System\SystemConfig\Util\ConfigReader;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Shopware\Tests\Unit\Core\System\SystemConfig\Service\_fixtures\ValidConfigPlugin\ValidConfigPlugin;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ConfigReader::class)]
class ConfigReaderTest extends TestCase
{
    private ConfigReader $configReader;

    protected function setUp(): void
    {
        $this->configReader = new ConfigReader();
    }

    public function testConfigReaderWithValidConfig(): void
    {
        $actualConfig = $this->configReader->read(__DIR__ . '/_fixtures/valid_config.xml');

        static::assertSame($this->getExpectedConfig(), $actualConfig);
    }

    public function testConfigReaderIgnoresACommentBeforeTheRootElement(): void
    {
        $config = $this->configReader->read(__DIR__ . '/_fixtures/config_with_leading_comment.xml');

        static::assertCount(1, $config);
        static::assertSame(['en-GB' => 'Basic configuration'], $config[0]['cards'][0]['title']);
        static::assertSame('email', $config[0]['cards'][0]['elements'][0]['name']);
    }

    public function testConfigReaderWithInvalidPath(): void
    {
        $this->expectException(UtilException::class);

        $this->configReader->read(__DIR__ . '/config.xml');
    }

    public function testConfigReaderWithInvalidConfig(): void
    {
        $this->expectException(UtilException::class);

        $this->configReader->read(__DIR__ . '/_fixtures/invalid_config.xml');
    }

    public function testConfigReaderRejectsADuplicateInputFieldNameInTwoCards(): void
    {
        $file = __DIR__ . '/_fixtures/duplicate_field_name_in_cards.xml';

        // libxml appends the location of the duplicate to this message, the exception message only has to start with it
        $this->expectExceptionObject(UtilException::xmlParsingException(
            $file,
            '[ERROR 1877] Element \'name\': Duplicate key-sequence [\'email\'] in unique identity-constraint \'uniqueInputFieldName\'.'
        ));

        $this->configReader->read($file);
    }

    #[DataProvider('duplicateFieldNameInTabsProvider')]
    public function testConfigReaderRejectsADuplicateInputFieldNameInTabs(string $fixture): void
    {
        $file = __DIR__ . '/_fixtures/' . $fixture;

        $this->expectExceptionObject(FeatureException::error(\sprintf(
            'Tried to access deprecated functionality: The input field name "email" is used more than once in "%s". Input field names must be unique across all cards and tabs of a configuration, duplicates inside tabs will be rejected in v6.8.0.0.',
            $file
        )));

        $this->configReader->read($file);
    }

    /**
     * @deprecated tag:v6.8.0 - Tests the deprecated acceptance of duplicate input field names inside tabs, will be removed
     */
    #[DisabledFeatures(['v6.8.0.0'])]
    #[DataProvider('duplicateFieldNameInTabsProvider')]
    public function testConfigReaderStillReadsADuplicateInputFieldNameInTabs(string $fixture): void
    {
        $config = $this->configReader->read(__DIR__ . '/_fixtures/' . $fixture);

        $names = [];
        foreach ($config as $tab) {
            foreach ($tab['cards'] as $card) {
                foreach ($card['elements'] as $element) {
                    $names[] = $element['name'];
                }
            }
        }

        static::assertSame(['email', 'email'], $names);
    }

    public static function duplicateFieldNameInTabsProvider(): \Generator
    {
        yield 'same name in cards of two tabs' => ['duplicate_field_name_in_tabs.xml'];
        yield 'same name in a card and in a card of a tab' => ['duplicate_field_name_in_card_and_tab.xml'];
    }

    #[TestDox('Resolves a bundle config name with or without the xml suffix, and the default without a name')]
    #[DataProvider('bundleConfigNameProvider')]
    public function testGetConfigFromBundleResolvesTheConfigName(?string $bundleConfigName): void
    {
        $bundle = $this->validConfigPlugin();

        $config = $this->configReader->getConfigFromBundle($bundle, $bundleConfigName);

        static::assertSame($this->configReader->read($bundle->getPath() . '/Resources/config/config.xml'), $config);
    }

    public static function bundleConfigNameProvider(): \Generator
    {
        yield 'default config without a name' => [null];
        yield 'name without the suffix' => ['config'];
        yield 'name with the suffix' => ['config.xml'];
        yield 'name with the suffix in upper case' => ['config.XML'];
    }

    public function testGetConfigFromBundleThrowsForAnUnknownConfigName(): void
    {
        $this->expectExceptionObject(SystemConfigException::bundleConfigNotFound('Resources/config/missing.xml', 'ValidConfigPlugin'));

        $this->configReader->getConfigFromBundle($this->validConfigPlugin(), 'missing');
    }

    public function testGetConfigFromBundleKeepsTheSuffixOfANameWithATrailingNewline(): void
    {
        // the suffix is only stripped at the very end of the name, so the newline keeps it and the file is not found
        $this->expectExceptionObject(SystemConfigException::bundleConfigNotFound("Resources/config/config.xml\n.xml", 'ValidConfigPlugin'));

        $this->configReader->getConfigFromBundle($this->validConfigPlugin(), "config.xml\n");
    }

    private function validConfigPlugin(): ValidConfigPlugin
    {
        return new ValidConfigPlugin(active: true, basePath: __DIR__ . '/Service/_fixtures/ValidConfigPlugin');
    }

    /**
     * @return array<mixed>
     */
    private function getExpectedConfig(): array
    {
        return [
            [
                'title' => null,
                'name' => null,
                'cards' => [
                    [
                        'title' => [
                            'en-GB' => 'Basic configuration',
                            'de-DE' => 'Grundeinstellungen',
                        ],
                        'name' => null,
                        'elements' => [
                            [
                                'type' => 'text',
                                'name' => 'email',
                                'copyable' => true,
                                'label' => [
                                    'en-GB' => 'eMail',
                                    'de-DE' => 'E-Mail',
                                ],
                                'placeholder' => [
                                    'en-GB' => 'Enter your eMail address',
                                    'de-DE' => 'Bitte gib deine E-Mail Adresse ein',
                                ],
                                'defaultValue' => '42',
                            ],
                            [
                                'type' => 'text',
                                'name' => 'stringWithQuoteDefaultValueRemovesQuotes',
                                'defaultValue' => '42',
                            ],
                            [
                                'type' => 'text',
                                'name' => 'nullDefault',
                                'defaultValue' => null,
                            ],
                            [
                                'type' => 'int',
                                'name' => 'int',
                                'defaultValue' => 42,
                            ],
                            [
                                'type' => 'float',
                                'name' => 'float',
                                'defaultValue' => 42.0,
                            ],
                            [
                                'type' => 'float',
                                'name' => 'floatWithStringValueExpectsValueIsCastedToFloat',
                                'defaultValue' => 42.5,
                            ],
                            [
                                'type' => 'bool',
                                'cacheRelevant' => true,
                                'name' => 'bool',
                                'defaultValue' => true,
                            ],
                            [
                                'type' => 'single-select',
                                'name' => 'mailMethod',
                                'options' => [
                                    [
                                        'id' => 'smtp',
                                        'name' => [
                                            'en-GB' => 'SMTP',
                                        ],
                                    ],
                                    [
                                        'id' => 'pop3',
                                        'name' => [
                                            'en-GB' => 'POP3',
                                        ],
                                    ],
                                ],
                                'label' => [
                                    'en-GB' => 'Mailing protocol',
                                    'de-DE' => 'E-Mail Versand Protokoll',
                                ],
                                'placeholder' => [
                                    'en-GB' => 'Choose your preferred transfer method',
                                    'de-DE' => 'Bitte wähle dein bevorzugtes Versand Protokoll',
                                ],
                                'defaultValue' => 'smtp',
                            ],
                            [
                                'type' => 'single-select',
                                'name' => 'period',
                                'options' => [
                                    [
                                        'id' => '30',
                                        'name' => [
                                            'en-GB' => '1 Month',
                                        ],
                                    ],
                                    [
                                        'id' => '60',
                                        'name' => [
                                            'en-GB' => '2 Months',
                                        ],
                                    ],
                                ],
                                'defaultValue' => '30',
                            ],
                            [
                                'componentName' => 'sw-select',
                                'cacheRelevant' => true,
                                'name' => 'mailMethodComponent',
                                'disabled' => true,
                                'options' => [
                                    [
                                        'id' => 'smtp',
                                        'name' => [
                                            'en-GB' => 'English smtp',
                                            'de-DE' => 'German smtp',
                                        ],
                                    ],
                                    [
                                        'id' => 'pop3',
                                        'name' => [
                                            'en-GB' => 'English pop3',
                                            'de-DE' => 'German pop3',
                                        ],
                                    ],
                                ],
                                'defaultValue' => 'pop3',
                            ],
                        ],
                        'subtitle' => [
                            'en-GB' => 'Basic configuration subtitle',
                            'de-DE' => 'Grundkonfiguration Untertitel',
                        ],
                    ],
                ],
            ],
        ];
    }
}
