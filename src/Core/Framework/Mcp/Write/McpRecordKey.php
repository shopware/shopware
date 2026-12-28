<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Write;

use Shopware\Core\Framework\Log\Package;

/**
 * @experimental stableVersion:v6.8.0
 *
 * @internal
 *
 * The primary key a record of a write payload is stored under, as {@see McpRecordExistence::keys()} resolves it.
 */
#[Package('framework')]
final readonly class McpRecordKey
{
    /**
     * @param non-empty-array<string, string> $identity the primary key fields that are no version, property name => hex id, in the order of the definition
     * @param array<string, string> $version the version fields of the primary key, property name => hex id, in the order of the definition
     */
    public function __construct(
        public array $identity,
        public array $version,
    ) {
    }

    /**
     * The whole key as one string, to compare keys of the same entity.
     */
    public function toString(): string
    {
        return implode('|', $this->identity) . '@' . implode('|', $this->version);
    }
}
