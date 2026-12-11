<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Migration\V6_7\Migration1796983329AddCurrentEnglishUnitaryAuthorities;

/**
 * @internal
 */
#[Package('fundamentals@discovery')]
#[CoversClass(Migration1796983329AddCurrentEnglishUnitaryAuthorities::class)]
class Migration1796983329AddCurrentEnglishUnitaryAuthoritiesTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();

        $this->connection->executeStatement(
            'DELETE FROM country_state WHERE short_code IN (:shortCodes)',
            ['shortCodes' => array_keys(Migration1796983329AddCurrentEnglishUnitaryAuthorities::STATES)],
            ['shortCodes' => ArrayParameterType::STRING]
        );
    }

    protected function tearDown(): void
    {
        (new Migration1796983329AddCurrentEnglishUnitaryAuthorities())->update($this->connection);
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1796983329, (new Migration1796983329AddCurrentEnglishUnitaryAuthorities())->getCreationTimestamp());
    }

    public function testUpdateAddsTheStatesToTheUnitedKingdomOnce(): void
    {
        $migration = new Migration1796983329AddCurrentEnglishUnitaryAuthorities();
        $migration->update($this->connection);
        $migration->update($this->connection);

        $states = $this->connection->fetchAllKeyValue(
            'SELECT cs.short_code, COUNT(*)
             FROM country_state cs
             INNER JOIN country c ON c.id = cs.country_id
             WHERE c.iso = \'GB\' AND cs.short_code IN (:shortCodes) AND cs.active = 1
             GROUP BY cs.short_code',
            ['shortCodes' => array_keys(Migration1796983329AddCurrentEnglishUnitaryAuthorities::STATES)],
            ['shortCodes' => ArrayParameterType::STRING]
        );

        static::assertEquals(['GB-BCP' => 1, 'GB-NNH' => 1, 'GB-WNH' => 1], $states);
    }

    public function testUpdateAddsEnglishAndGermanNames(): void
    {
        (new Migration1796983329AddCurrentEnglishUnitaryAuthorities())->update($this->connection);

        $names = $this->connection->fetchFirstColumn(
            'SELECT DISTINCT cst.name
             FROM country_state_translation cst
             INNER JOIN country_state cs ON cs.id = cst.country_state_id
             INNER JOIN language l ON l.id = cst.language_id
             INNER JOIN locale lo ON lo.id = l.locale_id
             WHERE cs.short_code = \'GB-BCP\' AND lo.code IN (\'en-GB\', \'de-DE\')'
        );

        static::assertSame(['Bournemouth, Christchurch and Poole'], $names);

        $languageCount = (int) $this->connection->fetchOne(
            'SELECT COUNT(*)
             FROM country_state_translation cst
             INNER JOIN country_state cs ON cs.id = cst.country_state_id
             WHERE cs.short_code = \'GB-BCP\''
        );

        static::assertGreaterThanOrEqual(2, $languageCount);
    }
}
