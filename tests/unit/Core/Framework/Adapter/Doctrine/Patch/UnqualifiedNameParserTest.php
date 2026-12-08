<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Doctrine\Patch;

use Doctrine\DBAL\Schema\Name\Parser\UnqualifiedNameParser;
use Doctrine\DBAL\Schema\Name\Parsers;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(UnqualifiedNameParser::class)]
class UnqualifiedNameParserTest extends TestCase
{
    #[DataProvider('names')]
    public function testParsesSingleIdentifier(string $input, string $value, bool $quoted): void
    {
        $identifier = Parsers::getUnqualifiedNameParser()->parse($input)->getIdentifier();

        static::assertSame($value, $identifier->getValue());
        static::assertSame($quoted, $identifier->isQuoted());
    }

    public static function names(): \Generator
    {
        yield 'plain identifier stays unquoted' => ['idx_product', 'idx_product', false];
        yield 'unquoted dotted parts form one identifier' => ['fk.product.parent_id', 'fk.product.parent_id', false];
        yield 'quoting a dotted identifier is preserved' => ['`fk.product.parent_id`', 'fk.product.parent_id', true];
    }
}
