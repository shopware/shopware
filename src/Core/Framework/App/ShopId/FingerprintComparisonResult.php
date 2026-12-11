<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App\ShopId;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
readonly class FingerprintComparisonResult
{
    public int $score;

    /**
     * @param array<string, FingerprintMatch> $matchingFingerprints
     * @param array<string, FingerprintMismatch> $mismatchingFingerprints
     */
    public function __construct(
        public array $matchingFingerprints,
        public array $mismatchingFingerprints,
        public int $threshold,
    ) {
        $this->score = array_sum(array_map(static fn (FingerprintMismatch $mismatch): int => $mismatch->score, $mismatchingFingerprints));
    }

    public function getMismatchingFingerprint(string $identifier): ?FingerprintMismatch
    {
        return $this->mismatchingFingerprints[$identifier] ?? null;
    }

    public function isMatching(): bool
    {
        return $this->score < $this->threshold;
    }
}
