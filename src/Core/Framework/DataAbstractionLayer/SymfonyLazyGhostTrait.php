<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\VarExporter\LazyGhostTrait;

// @deprecated tag:v6.8.0 - will be removed, Symfony 8 removed `LazyGhostTrait`, use native lazy objects instead
// @phpstan-ignore classConstant.deprecatedTrait (only checks whether Symfony still has the trait)
if (trait_exists(LazyGhostTrait::class)) {
    /**
     * @internal
     */
    #[Package('framework')]
    trait SymfonyLazyGhostTrait
    {
        use LazyGhostTrait;
    }
} else {
    /**
     * @internal
     */
    #[Package('framework')]
    trait SymfonyLazyGhostTrait
    {
    }
}
