<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\VideoCaption;

use Shopware\Core\Content\Media\MediaException;
use Shopware\Core\Framework\Log\Package;

/**
 * Converts SubRip captions (.srt) to WebVTT, the only caption format browsers play.
 */
#[Package('discovery')]
final class SrtToWebVttConverter
{
    private const TIMING_PATTERN = '/^(\d{1,2}):(\d{2}):(\d{2})[,.](\d{1,3})\s*-->\s*(\d{1,2}):(\d{2}):(\d{2})[,.](\d{1,3})/';

    public function convert(string $srt): string
    {
        if (!mb_check_encoding($srt, 'UTF-8')) {
            throw MediaException::invalidFile('it is not UTF-8 encoded');
        }

        $srt = preg_replace('/^\xEF\xBB\xBF/', '', $srt) ?? $srt;
        $srt = str_replace(["\r\n", "\r"], "\n", $srt);

        $cues = [];

        foreach (preg_split('/\n{2,}/', trim($srt)) ?: [] as $block) {
            $cue = $this->convertBlock(explode("\n", $block));

            if ($cue !== null) {
                $cues[] = $cue;
            }
        }

        if ($cues === []) {
            throw MediaException::invalidFile('it contains no SubRip captions');
        }

        return "WEBVTT\n\n" . implode("\n\n", $cues) . "\n";
    }

    /**
     * @param list<string> $lines
     */
    private function convertBlock(array $lines): ?string
    {
        foreach ($lines as $index => $line) {
            if (preg_match(self::TIMING_PATTERN, trim($line), $time) !== 1) {
                continue;
            }

            $text = $this->convertText(\array_slice($lines, $index + 1));

            if ($text === '') {
                return null;
            }

            return \sprintf(
                "%02d:%s:%s.%s --> %02d:%s:%s.%s\n%s",
                (int) $time[1],
                $time[2],
                $time[3],
                str_pad($time[4], 3, '0'),
                (int) $time[5],
                $time[6],
                $time[7],
                str_pad($time[8], 3, '0'),
                $text,
            );
        }

        return null;
    }

    /**
     * Keeps the bold, italic and underline tags both formats share and drops SubRip-only markup.
     * Every other `&`, `<` and `>` is escaped, because WebVTT reads them as markup and `-->` as a cue timing.
     *
     * @param list<string> $lines
     */
    private function convertText(array $lines): string
    {
        $text = implode("\n", array_map(trim(...), $lines));
        $text = preg_replace('/\{\\\\[^}]*\}/', '', $text) ?? $text;
        $text = preg_replace('#</?font[^>]*>#i', '', $text) ?? $text;
        $text = str_replace('&', '&amp;', $text);
        $text = preg_replace('#<(?!/?[biu]>)#i', '&lt;', $text) ?? $text;
        $text = preg_replace('#(?<!<[biu])(?<!</[biu])>#i', '&gt;', $text) ?? $text;

        return trim($text);
    }
}
