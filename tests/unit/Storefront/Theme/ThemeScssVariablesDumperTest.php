<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Theme;

use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\TestDefaults;
use Shopware\Storefront\Theme\Event\ThemeCompilerEnrichScssVariablesEvent;
use Shopware\Storefront\Theme\ScssPhpCompiler;
use Shopware\Storefront\Theme\ThemeScssVariablesDumper;
use Symfony\Component\Asset\UrlPackage;
use Symfony\Component\Asset\VersionStrategy\EmptyVersionStrategy;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(ThemeScssVariablesDumper::class)]
class ThemeScssVariablesDumperTest extends TestCase
{
    private Filesystem $tempFilesystem;

    private EventDispatcher $eventDispatcher;

    protected function setUp(): void
    {
        $this->tempFilesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $this->eventDispatcher = new EventDispatcher();
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('configForDumpVariables')]
    public function testBuild(array $config, string $expected): void
    {
        $actual = $this->createDumper()->build($config, 'themeId', TestDefaults::SALES_CHANNEL, Context::createDefaultContext());

        static::assertSame($expected, $actual);
        static::assertSame([], $this->tempFilesystem->listContents('', true)->toArray());
    }

    public function testBuildDispatchesEnrichEvent(): void
    {
        $this->eventDispatcher->addListener(ThemeCompilerEnrichScssVariablesEvent::class, static function (ThemeCompilerEnrichScssVariablesEvent $event): void {
            static::assertSame(TestDefaults::SALES_CHANNEL, $event->getSalesChannelId());
            $event->addVariable('added-by-listener', '#000000');
        });

        $actual = $this->createDumper()->build([], 'themeId', TestDefaults::SALES_CHANNEL, Context::createDefaultContext());

        static::assertStringContainsString('$added-by-listener: #000000;', $actual);
    }

    public function testDumpWritesThemeFileAndFallback(): void
    {
        $dumper = $this->createDumper();
        $config = [
            'fields' => [
                'sw-color-brand-primary' => [
                    'type' => 'color',
                    'value' => '#008490',
                ],
            ],
        ];

        $path = $dumper->dump($config, 'themeId', TestDefaults::SALES_CHANNEL, Context::createDefaultContext());

        $expected = $dumper->build($config, 'themeId', TestDefaults::SALES_CHANNEL, Context::createDefaultContext());

        static::assertSame('theme-variables/themeId.scss', $path);
        static::assertSame($expected, $this->tempFilesystem->read('theme-variables/themeId.scss'));
        static::assertSame($expected, $this->tempFilesystem->read('theme-variables.scss'));
        static::assertStringContainsString('$sw-color-brand-primary: #008490;', $expected);
    }

    public function testBuildSanitizesInvalidValuesWhenValidationIsEnabled(): void
    {
        $dumper = new ThemeScssVariablesDumper(
            $this->tempFilesystem,
            new ScssPhpCompiler(),
            $this->eventDispatcher,
            [],
            ['^var\\(--custom\\)$'],
            true,
        );

        $dump = $dumper->build([
            'fields' => [
                'invalid-color' => ['type' => 'color', 'value' => 'not-a-color'],
                'valid-color' => ['type' => 'color', 'value' => '#008490'],
                'custom-allowed' => ['type' => 'color', 'value' => 'var(--custom)'],
            ],
        ], 'themeId', TestDefaults::SALES_CHANNEL, Context::createDefaultContext());

        static::assertStringContainsString('$invalid-color: #ffffff00;', $dump);
        static::assertStringContainsString('$valid-color: #008490;', $dump);
        static::assertStringContainsString('$custom-allowed: var(--custom);', $dump);
    }

    public function testWriteWritesThemeFileAndFallback(): void
    {
        $path = $this->createDumper()->write('themeId', '$theme-id: themeId;');

        static::assertSame('theme-variables/themeId.scss', $path);
        static::assertSame('$theme-id: themeId;', $this->tempFilesystem->read('theme-variables/themeId.scss'));
        static::assertSame('$theme-id: themeId;', $this->tempFilesystem->read('theme-variables.scss'));
    }

    public static function configForDumpVariables(): \Generator
    {
        yield 'finds config fields and returns string with scss variables' => [
            [
                'fields' => [
                    'sw-color-brand-primary' => [
                        'name' => 'sw-color-brand-primary',
                        'type' => 'color',
                        'value' => '#008490',
                    ],
                    'sw-color-brand-secondary' => [
                        'name' => 'sw-color-brand-secondary',
                        'type' => 'color',
                        'value' => '#526e7f',
                    ],
                    'sw-border-color' => [
                        'name' => 'sw-border-color',
                        'type' => 'color',
                        'value' => '#bcc1c7',
                    ],
                    'sw-custom-header' => [
                        'name' => 'sw-custom-header',
                        'type' => 'checkbox',
                        'value' => false,
                    ],
                    'sw-custom-footer' => [
                        'name' => 'sw-custom-header',
                        'type' => 'checkbox',
                        'value' => true,
                    ],
                    'sw-custom-cart' => [
                        'name' => 'sw-custom-header',
                        'type' => 'switch',
                        'value' => false,
                    ],
                    'sw-custom-product-box' => [
                        'name' => 'sw-custom-header',
                        'type' => 'switch',
                        'value' => true,
                    ],
                    'sw-text-field' => [
                        'name' => 'sw-text-field',
                        'type' => 'text',
                        'value' => '2px solid #000',
                    ],
                    'sw-custom-textarea' => [
                        'name' => 'sw-custom-textarea',
                        'type' => 'textarea',
                        'value' => '123',
                    ],
                    'sw-invalid-textarea' => [
                        'name' => 'sw-invalid-textarea',
                        'type' => 'media',
                        'value' => [123],
                    ],
                    'sw-custom-url' => [
                        'name' => 'sw-custom-url',
                        'type' => 'url',
                        'value' => 'https://www.shopware.com',
                    ],
                    'sw-custom-media' => [
                        'name' => 'sw-custom-media',
                        'type' => 'media',
                        'value' => '456',
                    ],
                    'sw-invalid-media' => [
                        'name' => 'sw-invalid-media',
                        'type' => 'media',
                        'value' => [false],
                    ],
                    'sw-invalid-type' => [
                        'name' => 'sw-invalid-type',
                        'value' => [false],
                    ],
                    'sw-multi-test' => [
                        'name' => 'sw-multi-test',
                        'type' => 'text',
                        'value' => [
                            'top',
                            'bottom',
                        ],
                        'custom' => [
                            'componentName' => 'sw-multi-select',
                            'options' => [
                                [
                                    'value' => 'bottom',
                                ],
                                [
                                    'value' => 'top',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            <<<PHP_EOL
// ATTENTION! This file is auto generated by the Shopware\Storefront\Theme\ThemeScssVariablesDumper and should not be edited.

\$theme-id: themeId;
\$sw-color-brand-primary: #008490;
\$sw-color-brand-secondary: #526e7f;
\$sw-border-color: #bcc1c7;
\$sw-custom-header: 0;
\$sw-custom-footer: 1;
\$sw-custom-cart: 0;
\$sw-custom-product-box: 1;
\$sw-text-field: 2px solid #000;
\$sw-custom-textarea: '123';
\$sw-custom-url: 'https://www.shopware.com';
\$sw-custom-media: '456';
\$sw-asset-theme-url: 'http://localhost';

PHP_EOL,
        ];

        yield 'ignores fields with scss config property set to false' => [
            [
                'fields' => [
                    'sw-color-brand-primary' => [
                        'name' => 'sw-color-brand-primary',
                        'type' => 'color',
                        'value' => '#008490',
                    ],
                    'sw-color-brand-secondary' => [
                        'name' => 'sw-color-brand-secondary',
                        'type' => 'color',
                        'value' => '#526e7f',
                    ],
                    // Prevent adding field as sass variable
                    'sw-ignore-me' => [
                        'name' => 'sw-border-color',
                        'type' => 'text',
                        'value' => 'Foo bar',
                        'scss' => false,
                    ],
                ],
            ],
            <<<PHP_EOL
// ATTENTION! This file is auto generated by the Shopware\Storefront\Theme\ThemeScssVariablesDumper and should not be edited.

\$theme-id: themeId;
\$sw-color-brand-primary: #008490;
\$sw-color-brand-secondary: #526e7f;
\$sw-asset-theme-url: 'http://localhost';

PHP_EOL,
        ];
        yield 'HasNoConfigFieldsAndReturnsOnlyDefaultVariables' => [
            [
                'blocks' => [
                    'themeColors' => [
                        'label' => [
                            'en-GB' => 'Theme colours',
                            'de-DE' => 'Theme-Farben',
                        ],
                    ],
                    'typography' => [
                        'label' => [
                            'en-GB' => 'Typography',
                            'de-DE' => 'Typografie',
                        ],
                    ],
                ],
            ],
            '// ATTENTION! This file is auto generated by the Shopware\Storefront\Theme\ThemeScssVariablesDumper and should not be edited.

$theme-id: themeId;
$sw-asset-theme-url: \'http://localhost\';
',
        ];
        yield 'MayHaveZeroValueButNotNull' => [
            [
                'fields' => [
                    'sw-zero-margin' => [
                        'name' => 'sw-zero-margin',
                        'type' => 'text',
                        'value' => 0,
                    ],
                    'sw-null-margin' => [
                        'name' => 'sw-null-margin',
                        'type' => 'text',
                        'value' => null,
                    ],
                    'sw-unset-margin' => [
                        'name' => 'sw-unset-margin',
                        'type' => 'text',
                    ],
                    'sw-empty-margin' => [
                        'name' => 'sw-empty-margin',
                        'type' => 'text',
                        'value' => '',
                    ],
                ],
            ],
            <<<PHP_EOL
// ATTENTION! This file is auto generated by the Shopware\Storefront\Theme\ThemeScssVariablesDumper and should not be edited.

\$theme-id: themeId;
\$sw-zero-margin: 0;
\$sw-null-margin: null;
\$sw-unset-margin: null;
\$sw-empty-margin: null;
\$sw-asset-theme-url: 'http://localhost';

PHP_EOL,
        ];
    }

    private function createDumper(): ThemeScssVariablesDumper
    {
        return new ThemeScssVariablesDumper(
            $this->tempFilesystem,
            static::createStub(ScssPhpCompiler::class),
            $this->eventDispatcher,
            ['theme' => new UrlPackage(['http://localhost'], new EmptyVersionStrategy())],
        );
    }
}
