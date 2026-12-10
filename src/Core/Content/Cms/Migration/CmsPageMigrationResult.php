<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('discovery')]
final readonly class CmsPageMigrationResult
{
    /**
     * @param string|null $layoutId the saved content layout, null on a dry run
     * @param list<array<string, mixed>> $payload the migrated elements as they were attached to the layout
     * @param list<string> $notes everything the migration dropped, replaced or could not carry over
     */
    public function __construct(
        public ?string $layoutId,
        public string $rootSource,
        public array $payload,
        public array $notes,
    ) {
    }
}
