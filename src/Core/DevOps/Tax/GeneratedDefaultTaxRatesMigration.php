<?php declare(strict_types=1);

namespace Shopware\Core\DevOps\Tax;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('checkout')]
final readonly class GeneratedDefaultTaxRatesMigration
{
    public function __construct(
        public string $className,
        public string $migration,
        public string $test,
    ) {
    }
}
