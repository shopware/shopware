<?php declare(strict_types=1);

namespace Shopware\Core\Test\Stub\ContentSystem;

use Shopware\Core\Framework\ContentSystem\Layout\Type\Registry\AbstractContentSystemElementTypeRegistry;
use Shopware\Core\Framework\ContentSystem\Layout\Type\RepeatedSlotResolver;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingInterpolator;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingTokenParser;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingConsumers;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingRuntimeResolver;
use Shopware\Core\Framework\ContentSystem\Mapping\MappingTypeCompatibility;
use Shopware\Core\Framework\ContentSystem\Mapping\Registry\AbstractContentSystemMappingCandidateRegistry;
use Shopware\Core\Framework\ContentSystem\Mapping\StoredMappingInspector;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\HtmlSanitizer;

/**
 * Shared mapping admission wiring; tests supply their own type and candidate registries.
 *
 * @internal
 *
 * @codeCoverageIgnore
 */
#[Package('framework')]
final class MappingTestFactory
{
    /**
     * A narrow `basic` set for tests, so they do not depend on the configured one. Every other tag is removed and keeps
     * its text, except `script` and `style`, whose content is dropped. In production, the interpolator's sanitizer uses
     * the `basic` set from `shopware.html_sanitizer.sets`.
     */
    public const ALLOWED_HTML_TAGS = ['b', 'p', 'strong'];

    public static function inspector(AbstractContentSystemElementTypeRegistry $types, AbstractContentSystemMappingCandidateRegistry $candidates, InlineMappingTokenParser $parser = new InlineMappingTokenParser()): StoredMappingInspector
    {
        return new StoredMappingInspector($types, $candidates, new MappingTypeCompatibility(), new MappingConsumers(), $parser, new RepeatedSlotResolver($types));
    }

    public static function interpolator(AbstractContentSystemMappingCandidateRegistry $candidates, StoredMappingInspector $inspector, bool $htmlSanitizerEnabled = true): InlineMappingInterpolator
    {
        return new InlineMappingInterpolator(
            new MappingRuntimeResolver($candidates, $inspector),
            new HtmlSanitizer(
                cacheEnabled: false,
                sets: ['basic' => ['tags' => self::ALLOWED_HTML_TAGS]],
                enabled: $htmlSanitizerEnabled,
            ),
        );
    }
}
