<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\AiOrigin\Processor;

use Shopware\Core\Content\Media\AiOrigin\ImageProvenance;
use Shopware\Core\Content\Media\AiOrigin\MediaAiOrigin;
use Shopware\Core\Framework\Log\Package;

/**
 * Reads the digital source type that providers write into XMP, mostly as the IPTC property, sometimes in their own namespace:
 * - IPTC `Iptc4xmpExt:DigitalSourceType`: Google, Meta, Midjourney, Adobe and others, often next to a C2PA manifest.
 *   Unlike C2PA it survives tools that keep XMP but drop unknown segments.
 * - Graswald AI `Digital_source_type` in its own namespace, with a bare term such as "TrainedAlgorithmicMedia".
 *
 * Without an AI source type, properties that only show AI use still count: the AI properties of IPTC Photo Metadata
 * 2025.1 (the AI system, the prompt) and Graswald's `AI_generated`. They do not say whether AI generated or edited
 * the image, so the image counts as generated.
 *
 * @internal
 *
 * @experimental stableVersion:v6.8.0 feature:MEDIA_AI_ORIGIN
 */
#[Package('discovery')]
class XmpDigitalSourceTypeProcessor implements AiOriginProcessorInterface
{
    private const GRASWALD_NAMESPACE = 'http://graswald.com/xmp/custom/';

    /**
     * The property that holds the digital source type, by namespace.
     */
    private const SOURCE_TYPE_PROPERTIES = [
        ImageProvenance::IPTC_EXTENSION_NAMESPACE => 'DigitalSourceType',
        self::GRASWALD_NAMESPACE => 'Digital_source_type',
    ];

    /**
     * Properties that show AI use, by namespace.
     */
    private const AI_USE_PROPERTIES = [
        ImageProvenance::IPTC_EXTENSION_NAMESPACE => ['AISystemUsed', 'AISystemVersionUsed', 'AIPromptInformation', 'AIPromptWriterName'],
        self::GRASWALD_NAMESPACE => ['AI_generated'],
    ];

    public function process(ImageProvenance $provenance): ?MediaAiOrigin
    {
        $origins = [];
        foreach (self::SOURCE_TYPE_PROPERTIES as $namespace => $property) {
            foreach ($provenance->xmpValues($namespace, $property) as $digitalSourceType) {
                $origins[] = MediaAiOrigin::fromDigitalSourceType($digitalSourceType);
            }
        }

        if (\in_array(MediaAiOrigin::Generated, $origins, true)) {
            return MediaAiOrigin::Generated;
        }

        if (\in_array(MediaAiOrigin::Modified, $origins, true)) {
            return MediaAiOrigin::Modified;
        }

        if ($this->showsAiUse($provenance)) {
            return MediaAiOrigin::Generated;
        }

        return null;
    }

    private function showsAiUse(ImageProvenance $provenance): bool
    {
        foreach (self::AI_USE_PROPERTIES as $namespace => $properties) {
            foreach ($properties as $property) {
                if ($provenance->xmpValues($namespace, $property) !== []) {
                    return true;
                }
            }
        }

        return false;
    }
}
