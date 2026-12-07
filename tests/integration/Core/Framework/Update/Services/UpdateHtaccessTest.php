<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Update\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Update\Services\UpdateHtaccess;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
#[Package('framework')]
class UpdateHtaccessTest extends TestCase
{
    private const INSTRUCTIONS = '# The directives (lines) between "# BEGIN Shopware" and "# END Shopware" are dynamically generated. Any changes to the directives between these markers will be overwritten.';

    private const CURRENT = "BEFORE\n# BEGIN Shopware\nOLD\n# END Shopware\nAFTER";

    private Filesystem $filesystem;

    private string $directory;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->directory = sys_get_temp_dir() . '/' . uniqid('update-htaccess-test-', true);
        $this->filesystem->mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->directory);
    }

    public function testAReadOnlyDistFileUpdatesTheBlock(): void
    {
        $htaccess = $this->directory . '/.htaccess';
        $this->filesystem->dumpFile($htaccess, self::CURRENT);
        $this->filesystem->dumpFile($htaccess . '.dist', "# BEGIN Shopware\nNEW\n# END Shopware");
        $this->filesystem->chmod($htaccess . '.dist', 0444);

        (new UpdateHtaccess($htaccess))->update();

        static::assertStringEqualsFile($htaccess, "BEFORE\n# BEGIN Shopware\n" . self::INSTRUCTIONS . "\nNEW\n# END Shopware\nAFTER");
    }

    #[DataProvider('distFileWithoutBlockProvider')]
    public function testADistFileWithoutBlockLeavesTheHtaccessUntouched(string $distHtaccess, int $distMode): void
    {
        $htaccess = $this->directory . '/.htaccess';
        $this->filesystem->dumpFile($htaccess, self::CURRENT);
        $this->filesystem->dumpFile($htaccess . '.dist', $distHtaccess);
        $this->filesystem->chmod($htaccess . '.dist', $distMode);

        (new UpdateHtaccess($htaccess))->update();

        static::assertStringEqualsFile($htaccess, self::CURRENT);
    }

    /**
     * @return \Generator<string, array{string, int}>
     */
    public static function distFileWithoutBlockProvider(): \Generator
    {
        yield 'the dist file cannot be read' => ["# BEGIN Shopware\nNEW\n# END Shopware", 0000];
        yield 'the dist file has no markers' => ['NEW', 0644];
        yield 'the dist file has an empty block' => ["# BEGIN Shopware\n# END Shopware", 0644];
        yield 'the dist file is empty' => ['', 0644];
    }
}
