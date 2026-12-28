<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Write;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Write\McpRecordKey;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(McpRecordKey::class)]
class McpRecordKeyTest extends TestCase
{
    private const ID_A = '0190a5f0e5a07b6a8f3e1d2c3b4a5968';
    private const ID_B = '0190a5f0e5a07b6a8f3e1d2c3b4a5969';
    private const DRAFT = '0190a5f0e5a07b6a8f3e1d2c3b4a5980';

    public function testTheKeyAsAStringTellsKeysApart(): void
    {
        $live = new McpRecordKey(['id' => self::ID_A], ['versionId' => Defaults::LIVE_VERSION]);
        $draft = new McpRecordKey(['id' => self::ID_A], ['versionId' => self::DRAFT]);

        static::assertSame(self::ID_A . '@' . Defaults::LIVE_VERSION, $live->toString());
        static::assertNotSame($live->toString(), $draft->toString());
    }

    public function testAKeyOfSeveralFieldsJoinsThemInOrder(): void
    {
        $key = new McpRecordKey(['productId' => self::ID_A, 'categoryId' => self::ID_B], []);

        static::assertSame(self::ID_A . '|' . self::ID_B . '@', $key->toString());
    }
}
