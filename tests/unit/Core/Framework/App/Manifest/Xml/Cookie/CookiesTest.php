<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\App\Manifest\Xml\Cookie;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cookie\Service\CookieProvider;
use Shopware\Core\Framework\App\AppException;
use Shopware\Core\Framework\App\Manifest\Manifest;
use Shopware\Core\Framework\App\Manifest\Xml\Cookie\Cookies;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(Cookies::class)]
class CookiesTest extends TestCase
{
    public function testFromXml(): void
    {
        $manifest = Manifest::createFromXmlFile(__DIR__ . '/../../_fixtures/test/manifest.xml');

        static::assertNotNull($manifest->getCookies());
        static::assertCount(2, $manifest->getCookies()->getCookies());
    }

    public function testReadsCoreGroupAndConditions(): void
    {
        $cookies = $this->createManifest(<<<'XML'
            <cookie group="statistical" when-config="MyApp.config.enabled" when-not-empty="MyApp.config.id">
                <snippet-name>my.tracking</snippet-name>
                <cookie>my-tracking</cookie>
            </cookie>
            <group when-config="MyApp.config.chatEnabled">
                <snippet-name>my.group</snippet-name>
                <entries>
                    <cookie when-not-empty="MyApp.config.chatId">
                        <snippet-name>my.chat</snippet-name>
                        <cookie>my-chat</cookie>
                    </cookie>
                </entries>
            </group>
            XML)->getCookies()?->getCookies();

        static::assertSame([
            [
                'snippet_name' => CookieProvider::SNIPPET_NAME_COOKIE_GROUP_STATISTICAL,
                'entries' => [
                    [
                        'snippet_name' => 'my.tracking',
                        'cookie' => 'my-tracking',
                        'when_config' => 'MyApp.config.enabled',
                        'when_not_empty' => 'MyApp.config.id',
                    ],
                ],
            ],
            [
                'snippet_name' => 'my.group',
                'entries' => [
                    [
                        'snippet_name' => 'my.chat',
                        'cookie' => 'my-chat',
                        'when_not_empty' => 'MyApp.config.chatId',
                    ],
                ],
                'when_config' => 'MyApp.config.chatEnabled',
            ],
        ], $cookies);
    }

    #[DataProvider('provideInvalidCookies')]
    public function testRejectsInvalidCookies(string $cookies, string $expectedError): void
    {
        $this->expectException(AppException::class);
        $this->expectExceptionMessageMatches('/' . $expectedError . '/');

        $this->createManifest($cookies);
    }

    public static function provideInvalidCookies(): \Generator
    {
        yield 'group that is not provided by core' => [
            '<cookie group="unknown"><snippet-name>my.cookie</snippet-name><cookie>my-cookie</cookie></cookie>',
            'attribute \'group\'',
        ];
        yield 'cookie in a core group without a technical name' => [
            '<cookie group="statistical"><snippet-name>my.cookie</snippet-name></cookie>',
            'needs a "cookie" element',
        ];
        yield 'config key without its domain' => [
            '<cookie when-config="enabled"><snippet-name>my.cookie</snippet-name><cookie>my-cookie</cookie></cookie>',
            'attribute \'when-config\'',
        ];
    }

    private function createManifest(string $cookies): Manifest
    {
        return Manifest::createFromXml(<<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <manifest>
                <meta>
                    <name>MyApp</name>
                    <label>My app</label>
                    <author>shopware AG</author>
                    <copyright>(c) by shopware AG</copyright>
                    <version>1.0.0</version>
                    <license>MIT</license>
                </meta>
                <cookies>{$cookies}</cookies>
            </manifest>
            XML);
    }
}
