<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\VideoCaption;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\VideoCaption\VideoCaption;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(VideoCaption::class)]
class VideoCaptionTest extends TestCase
{
    public function testDisplayLabelPrefersTheLabel(): void
    {
        $caption = new VideoCaption(mediaId: 'file', language: 'de', label: 'Deutsch (leichte Sprache)');

        static::assertSame('Deutsch (leichte Sprache)', $caption->getDisplayLabel('en-GB'));
    }

    public function testDisplayLabelNamesTheLanguageInTheGivenLocale(): void
    {
        $caption = new VideoCaption(mediaId: 'file', language: 'de');

        static::assertSame('German', $caption->getDisplayLabel('en-GB'));
        static::assertSame('Deutsch', $caption->getDisplayLabel('de-DE'));
        static::assertSame('Allemand', $caption->getDisplayLabel('fr-FR'));
    }

    public function testDisplayLabelUsesThePrimaryLanguageOfARegionalTag(): void
    {
        $caption = new VideoCaption(mediaId: 'file', language: 'pt-BR');

        static::assertSame('Portuguese', $caption->getDisplayLabel('en-GB'));
    }

    public function testDisplayLabelFallsBackToTheTagOfAnUnknownLanguage(): void
    {
        $caption = new VideoCaption(mediaId: 'file', language: 'xx', label: '');

        static::assertSame('xx', $caption->getDisplayLabel('en-GB'));
    }

    public function testApiAlias(): void
    {
        static::assertSame('media_video_caption', (new VideoCaption(mediaId: 'file', language: 'en'))->getApiAlias());
    }
}
