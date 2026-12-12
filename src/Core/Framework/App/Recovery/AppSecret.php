<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App\Recovery;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\App\Recovery\AppSecretStoreTest
 */
#[Package('framework')]
readonly class AppSecret
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public string $appName,
        #[\SensitiveParameter]
        public string $secret,
        public ?\DateTimeImmutable $expiresAt = null,
        public array $payload = [],
    ) {
    }
}
