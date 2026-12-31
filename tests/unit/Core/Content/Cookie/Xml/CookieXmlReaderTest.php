<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cookie\Xml;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cookie\Service\CookieProvider;
use Shopware\Core\Content\Cookie\Xml\CookieXmlReader;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Exception\UtilXmlParsingException;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(CookieXmlReader::class)]
class CookieXmlReaderTest extends TestCase
{
    public function testReadsCookiesAndGroupsWithTheirConditions(): void
    {
        static::assertSame([
            [
                'snippet_name' => CookieProvider::SNIPPET_NAME_COOKIE_GROUP_STATISTICAL,
                'entries' => [
                    [
                        'cookie' => '_ga',
                        'snippet_name' => 'myPlugin.cookie.ga',
                        'snippet_description' => 'myPlugin.cookie.gaDescription',
                        'value' => '1',
                        'expiration' => '30',
                        'when_config' => 'MyPlugin.config.ga4Enabled',
                        'when_not_empty' => 'MyPlugin.config.ga4Id',
                    ],
                ],
            ],
            [
                'snippet_name' => 'myPlugin.cookie.standalone',
                'cookie' => 'my-standalone',
            ],
            [
                'snippet_name' => 'myPlugin.cookie.chatGroup',
                'entries' => [
                    [
                        'snippet_name' => 'myPlugin.cookie.chat',
                        'cookie' => 'my-chat',
                        'when_not_empty' => 'MyPlugin.config.chatId',
                    ],
                ],
                'when_config' => 'MyPlugin.config.chatEnabled',
            ],
        ], (new CookieXmlReader())->read(__DIR__ . '/_fixtures/cookies.xml'));
    }

    #[DataProvider('provideInvalidFiles')]
    public function testRejectsInvalidFileAndNamesIt(string $fileName, string $expectedError): void
    {
        $file = __DIR__ . '/_fixtures/' . $fileName;

        $this->expectException(UtilXmlParsingException::class);
        $this->expectExceptionMessageMatches('~' . preg_quote($file, '~') . '.*' . $expectedError . '~s');

        (new CookieXmlReader())->read($file);
    }

    public static function provideInvalidFiles(): \Generator
    {
        yield 'group that is not provided by core' => ['unknown-group.xml', 'attribute \'group\''];
        yield 'cookie without a technical name' => ['missing-cookie-name.xml', 'Missing child element'];
        yield 'config key without its domain' => ['incomplete-config-key.xml', 'attribute \'when-config\''];
    }
}
