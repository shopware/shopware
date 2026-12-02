<?php declare(strict_types=1);

namespace Shopware\Core\System\Snippet\Request;

use Shopware\Core\Framework\Log\Package;

/**
 * @codeCoverageIgnore
 */
#[Package('discovery')]
final class TranslationSourceRequest
{
    public function __construct(
        public bool $useReleasePackage = false,
    ) {
    }
}
