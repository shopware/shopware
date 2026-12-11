<?php declare(strict_types=1);

namespace Shopware\Tests\Migration\Core\V6_7;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Migration\V6_7\Migration1796982643FixVietnamAndCambodiaPostalCodePatterns;
use Shopware\Tests\Migration\MigrationTestTrait;

/**
 * @internal
 */
#[Package('fundamentals@discovery')]
#[CoversClass(Migration1796982643FixVietnamAndCambodiaPostalCodePatterns::class)]
class Migration1796982643FixVietnamAndCambodiaPostalCodePatternsTest extends TestCase
{
    use MigrationTestTrait;

    private Connection $connection;

    /**
     * @var array<string, string|null>
     */
    private array $originalPatterns = [];

    protected function setUp(): void
    {
        $this->connection = KernelLifecycleManager::getConnection();

        foreach (['VN', 'KH', 'RU'] as $iso) {
            $this->originalPatterns[$iso] = $this->getPattern($iso);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->originalPatterns as $iso => $pattern) {
            $this->setPattern($iso, $pattern);
        }
    }

    public function testGetCreationTimestamp(): void
    {
        static::assertSame(1796982643, (new Migration1796982643FixVietnamAndCambodiaPostalCodePatterns())->getCreationTimestamp());
    }

    public function testUpdateReplacesTheOutdatedPatterns(): void
    {
        $this->setPattern('VN', '\d{6}');
        $this->setPattern('KH', '\d{5}');

        $migration = new Migration1796982643FixVietnamAndCambodiaPostalCodePatterns();
        $migration->update($this->connection);
        $migration->update($this->connection);

        static::assertSame('\d{5,6}', $this->getPattern('VN'));
        static::assertSame('\d{5,6}', $this->getPattern('KH'));
    }

    public function testUpdateKeepsCustomizedPatterns(): void
    {
        $this->setPattern('VN', 'CUSTOM-\d{3}');
        $this->setPattern('KH', '\d{6}');

        (new Migration1796982643FixVietnamAndCambodiaPostalCodePatterns())->update($this->connection);

        static::assertSame('CUSTOM-\d{3}', $this->getPattern('VN'));
        static::assertSame('\d{6}', $this->getPattern('KH'));
    }

    public function testUpdateLeavesOtherCountriesWithTheSamePatternAlone(): void
    {
        $this->setPattern('RU', '\d{6}');

        (new Migration1796982643FixVietnamAndCambodiaPostalCodePatterns())->update($this->connection);

        static::assertSame('\d{6}', $this->getPattern('RU'));
    }

    #[DataProvider('postalCodeProvider')]
    public function testTheNewPatternMatchesRealPostalCodes(string $postalCode, bool $expected): void
    {
        static::assertSame($expected, preg_match('/^(?:\d{5,6})$/D', $postalCode) === 1);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function postalCodeProvider(): iterable
    {
        yield 'Vietnam, Ho Chi Minh City' => ['70010', true];
        yield 'Vietnam, Da Nang' => ['55999', true];
        yield 'Cambodia, Phnom Penh' => ['120101', true];
        yield 'Cambodia, Phnom Penh 2' => ['120108', true];
        yield 'four digits' => ['1201', false];
        yield 'seven digits' => ['1201011', false];
        yield 'letters' => ['12A01', false];
    }

    private function getPattern(string $iso): ?string
    {
        $pattern = $this->connection->fetchOne('SELECT `default_postal_code_pattern` FROM `country` WHERE `iso` = :iso', ['iso' => $iso]);

        return $pattern === false ? null : $pattern;
    }

    private function setPattern(string $iso, ?string $pattern): void
    {
        $this->connection->executeStatement(
            'UPDATE `country` SET `default_postal_code_pattern` = :pattern WHERE `iso` = :iso',
            ['pattern' => $pattern, 'iso' => $iso]
        );
    }
}
