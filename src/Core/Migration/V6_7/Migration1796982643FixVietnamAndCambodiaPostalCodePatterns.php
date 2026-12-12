<?php declare(strict_types=1);

namespace Shopware\Core\Migration\V6_7;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * @internal
 */
#[Package('fundamentals@discovery')]
class Migration1796982643FixVietnamAndCambodiaPostalCodePatterns extends MigrationStep
{
    /**
     * Vietnam switched to 5-digit postal codes in 2018, and Cambodia now uses 6-digit ones.
     * Both patterns keep accepting the previous length.
     *
     * @var array<string, array{old: string, new: string}>
     */
    private const PATTERNS = [
        'VN' => ['old' => '\d{6}', 'new' => '\d{5,6}'],
        'KH' => ['old' => '\d{5}', 'new' => '\d{5,6}'],
    ];

    public function getCreationTimestamp(): int
    {
        return 1796982643;
    }

    public function update(Connection $connection): void
    {
        foreach (self::PATTERNS as $iso => $pattern) {
            $connection->executeStatement(
                'UPDATE `country` SET `default_postal_code_pattern` = :new WHERE `iso` = :iso AND `default_postal_code_pattern` = :old',
                ['new' => $pattern['new'], 'iso' => $iso, 'old' => $pattern['old']]
            );
        }
    }
}
