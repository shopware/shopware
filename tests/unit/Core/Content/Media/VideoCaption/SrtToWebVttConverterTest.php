<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Media\VideoCaption;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Media\MediaException;
use Shopware\Core\Content\Media\VideoCaption\SrtToWebVttConverter;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(SrtToWebVttConverter::class)]
class SrtToWebVttConverterTest extends TestCase
{
    public function testConvertsCuesWithHeaderAndDotTimestamps(): void
    {
        $srt = "1\n00:00:00,500 --> 00:00:02,500\nA small toy robot rolls in.\n\n"
            . "2\n00:00:02,500 --> 00:00:05,000\nIt stops\nand looks around.\n";

        static::assertSame(
            "WEBVTT\n\n"
            . "00:00:00.500 --> 00:00:02.500\nA small toy robot rolls in.\n\n"
            . "00:00:02.500 --> 00:00:05.000\nIt stops\nand looks around.\n",
            (new SrtToWebVttConverter())->convert($srt),
        );
    }

    public function testHandlesByteOrderMarkWindowsLineEndingsAndShortHours(): void
    {
        $srt = "\xEF\xBB\xBF1\r\n1:02:03,5 --> 1:02:04,25\r\nHello\r\n\r\n";

        static::assertSame(
            "WEBVTT\n\n01:02:03.500 --> 01:02:04.250\nHello\n",
            (new SrtToWebVttConverter())->convert($srt),
        );
    }

    public function testKeepsSharedFormattingAndDropsSubRipOnlyMarkup(): void
    {
        $srt = "1\n00:00:01,000 --> 00:00:02,000\n{\\an8}<font color=\"#ff0000\"><i>Careful</i></font> now\n";

        static::assertSame(
            "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\n<i>Careful</i> now\n",
            (new SrtToWebVttConverter())->convert($srt),
        );
    }

    public function testEscapesCharactersWebVttReadsAsMarkup(): void
    {
        $srt = "1\n00:00:01,000 --> 00:00:02,000\nTom & Jerry: 3 < 5\nsee a --> <b>b</b>\n";

        static::assertSame(
            "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nTom &amp; Jerry: 3 &lt; 5\nsee a --&gt; <b>b</b>\n",
            (new SrtToWebVttConverter())->convert($srt),
        );
    }

    public function testSkipsBlocksWithoutTimingOrText(): void
    {
        $srt = "Subtitles by someone\n\n1\n00:00:01,000 --> 00:00:02,000\n\n\n2\n00:00:03,000 --> 00:00:04,000\nKept\n";

        static::assertSame(
            "WEBVTT\n\n00:00:03.000 --> 00:00:04.000\nKept\n",
            (new SrtToWebVttConverter())->convert($srt),
        );
    }

    public function testThrowsWhenTheFileIsNotUtf8Encoded(): void
    {
        $srt = mb_convert_encoding("1\n00:00:01,000 --> 00:00:02,000\nGrüße\n", 'Windows-1252', 'UTF-8');

        $this->expectExceptionObject(MediaException::invalidFile('it is not UTF-8 encoded'));

        (new SrtToWebVttConverter())->convert($srt);
    }

    public function testThrowsWhenTheFileContainsNoCaptions(): void
    {
        $this->expectExceptionObject(MediaException::invalidFile('it contains no SubRip captions'));

        (new SrtToWebVttConverter())->convert("NOT A SUBTITLE FILE\n\n00:00:xx,000 -> 00:00:02\nBroken cue\n");
    }
}
