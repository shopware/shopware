<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\AiOrigin\Processor;

use Shopware\Core\Content\Media\AiOrigin\ImageProvenance;
use Shopware\Core\Content\Media\AiOrigin\MediaAiOrigin;
use Shopware\Core\Framework\Log\Package;

/**
 * Recognises tools by a PNG text chunk that only they write:
 * - Fooocus: `fooocus_scheme`, which names the format of its `parameters` chunk,
 *   "fooocus" for its own JSON, "a1111" for the AUTOMATIC1111 format (https://github.com/lllyasviel/Fooocus)
 * - InvokeAI 3 and later: `invokeai_metadata` and `invokeai_graph` (https://github.com/invoke-ai/InvokeAI)
 *
 * @internal
 *
 * @experimental stableVersion:v6.8.0 feature:MEDIA_AI_ORIGIN
 */
#[Package('discovery')]
class GeneratorTextChunkProcessor implements AiOriginProcessorInterface
{
    private const KEYWORDS = ['fooocus_scheme', 'invokeai_metadata', 'invokeai_graph'];

    public function process(ImageProvenance $provenance): ?MediaAiOrigin
    {
        foreach (self::KEYWORDS as $keyword) {
            if (isset($provenance->textChunks[$keyword])) {
                return MediaAiOrigin::Generated;
            }
        }

        return null;
    }
}
