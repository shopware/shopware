<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\DevOps\Tax;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\DevOps\Tax\MonorepoCheck;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\Stub\Framework\Util\InMemoryUtilFilesystem;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(MonorepoCheck::class)]
class MonorepoCheckTest extends TestCase
{
    private const COMPOSER_JSON = '/project/composer.json';

    public function testIsMonorepoForThePlatformPackage(): void
    {
        static::assertTrue($this->isMonorepo('{"name": "shopware/platform"}'));
    }

    public function testIsNoMonorepoWithoutComposerJson(): void
    {
        static::assertFalse((new MonorepoCheck('/project', new InMemoryUtilFilesystem()))->isMonorepo());
    }

    #[DataProvider('foreignComposerJsonProvider')]
    public function testIsNoMonorepoForOtherComposerJson(string $composerJson): void
    {
        static::assertFalse($this->isMonorepo($composerJson));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignComposerJsonProvider(): iterable
    {
        yield 'other package' => ['{"name": "shopware/production"}'];
        yield 'no name' => ['{"require": {}}'];
        yield 'invalid json' => ['{not json'];
        yield 'scalar json' => ['"shopware/platform"'];
    }

    private function isMonorepo(string $composerJson): bool
    {
        return (new MonorepoCheck('/project', new InMemoryUtilFilesystem([self::COMPOSER_JSON => $composerJson])))->isMonorepo();
    }
}
