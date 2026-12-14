<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\VideoCaption;

use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Struct;
use Symfony\Component\Intl\Exception\MissingResourceException;
use Symfony\Component\Intl\Languages;

/**
 * A caption file (WebVTT) linked to a video media entity.
 */
#[Package('discovery')]
final class VideoCaption extends Struct
{
    public function __construct(
        public string $mediaId,
        public string $language,
        public ?string $label = null,
        public bool $default = false,
        public ?MediaEntity $media = null,
    ) {
    }

    /**
     * The name players show in their caption menu: the label, or the name of the language in the given locale.
     * Falls back to the language tag when the language is unknown.
     */
    public function getDisplayLabel(?string $displayLocale = null): string
    {
        if ($this->label !== null && $this->label !== '') {
            return $this->label;
        }

        $primaryLanguage = strtolower(explode('-', $this->language)[0]);
        $displayLocale = $displayLocale === null ? null : str_replace('-', '_', $displayLocale);

        try {
            $name = Languages::getName($primaryLanguage, $displayLocale);

            return mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
        } catch (MissingResourceException) {
            return $this->language;
        }
    }

    public function getApiAlias(): string
    {
        return 'media_video_caption';
    }
}
