<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media;

use Shopware\Core\Framework\Log\Package;

/**
 * Marks a media file as made or changed with generative AI.
 * The two cases are the two AI terms of the IPTC Digital Source Type vocabulary, which C2PA uses as well.
 * A media without an AI signal has no case (`null`).
 *
 * @see https://cv.iptc.org/newscodes/digitalsourcetype/
 *
 * @codeCoverageIgnore
 */
#[Package('discovery')]
enum MediaAiOrigin: string implements \JsonSerializable
{
    /**
     * The whole image was created by a generative AI model.
     * IPTC: `trainedAlgorithmicMedia` ("Created using Generative AI").
     */
    case Generated = 'ai_generated';

    /**
     * An existing image was changed with generative AI, or AI-generated parts were combined with other content.
     * IPTC: `compositeWithTrainedAlgorithmicMedia` ("Edited using Generative AI")
     * and `compositeSynthetic` ("Composite including generative AI elements").
     */
    case Modified = 'ai_modified';

    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
