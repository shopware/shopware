<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\App\Feature;

use Shopware\Core\Framework\App\Feature\AppFeatureConfig;

/**
 * @internal
 */
final readonly class StubFeatureConfig implements AppFeatureConfig
{
    public function __construct(
        public string $name,
        public string $value,
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }
}
