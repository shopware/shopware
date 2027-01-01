<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Deprecation\BCChange;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * Signals that the inheritance chain of the class will change in the given version.
 *
 * Classes extending the annotated class, and call sites type-hinting or `instanceof`-checking
 * against one of its current ancestors, must adjust before the change happens if they rely on a
 * part of the hierarchy that goes away. The required `$description` states what will change;
 * `$newParentClass` identifies the replacement parent class when there is one.
 */
#[Package('framework')]
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class ClassHierarchyChange implements CallSiteCompatibilityChange, ExtenderCompatibilityChange
{
    public function __construct(
        public string $version,
        public string $description,
        /**
         * @var class-string|null
         */
        public ?string $newParentClass = null,
    ) {
    }
}
