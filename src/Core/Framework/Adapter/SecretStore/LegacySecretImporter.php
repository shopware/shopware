<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\SecretStore;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
interface LegacySecretImporter
{
    /**
     * Return the number of credentials moved to the current store.
     * Abort on unreadable credentials and allow a subsequent run to resume.
     */
    public function importLegacySecrets(): int;
}
