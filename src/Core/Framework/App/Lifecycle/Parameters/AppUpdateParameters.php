<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App\Lifecycle\Parameters;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * @codeCoverageIgnore This is a simple DTO and does not require tests
 */
#[Package('framework')]
final readonly class AppUpdateParameters
{
    public function __construct(
        public bool $acceptPermissions = true,
        /** Only applies when the update completes an unfinished installation. */
        public bool $activateOnInstall = false,
    ) {
    }
}
