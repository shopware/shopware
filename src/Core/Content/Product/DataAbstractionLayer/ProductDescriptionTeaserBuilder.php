<?php declare(strict_types=1);

namespace Shopware\Core\Content\Product\DataAbstractionLayer;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\HtmlSanitizer;

/**
 * Single source of truth for deriving the `descriptionTeaser` from a product description: the
 * description is passed through the html_sanitizer (field key `product_translation.descriptionTeaser`),
 * stripped of any remaining tags, also when the sanitizer is disabled, and then truncated.
 *
 * @internal
 */
#[Package('inventory')]
class ProductDescriptionTeaserBuilder
{
    public const TEASER_FIELD = 'product_translation.descriptionTeaser';

    private const MAX_LENGTH = 512;

    public function __construct(private readonly HtmlSanitizer $sanitizer)
    {
    }

    public function build(?string $description): ?string
    {
        if ($description === null || $description === '') {
            return $description;
        }

        $stripped = htmlspecialchars(
            $this->sanitizer->stripTags($this->sanitizer->sanitize($description, [], false, self::TEASER_FIELD)),
            \ENT_NOQUOTES | \ENT_HTML5,
            'UTF-8',
            double_encode: false,
        );

        return mb_substr($stripped, 0, self::MAX_LENGTH);
    }
}
