<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Layout\RootAssociation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationPathRule;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(RootAssociationPathRule::class)]
class RootAssociationPathRuleTest extends TestCase
{
    #[DataProvider('validPathProvider')]
    #[TestDox('accepts $_dataName')]
    public function testAcceptsAPathOfNonEmptySegments(string $path): void
    {
        static::assertTrue((new RootAssociationPathRule())->isValidPath($path));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validPathProvider(): iterable
    {
        yield 'one segment' => ['manufacturer'];
        yield 'nested segments' => ['manufacturer.media'];
        yield 'three segments' => ['properties.group.translations'];
    }

    #[DataProvider('invalidPathProvider')]
    #[TestDox('rejects $_dataName')]
    public function testRejectsAPathWithAnEmptySegment(string $path): void
    {
        static::assertFalse((new RootAssociationPathRule())->isValidPath($path));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidPathProvider(): iterable
    {
        yield 'an empty path' => [''];
        yield 'a leading dot' => ['.media'];
        yield 'a trailing dot' => ['media.'];
        yield 'an empty inner segment' => ['manufacturer..media'];
    }

    #[DataProvider('validListProvider')]
    #[TestDox('accepts $_dataName as a list')]
    public function testAcceptsAListOfValidPaths(mixed $value): void
    {
        static::assertTrue((new RootAssociationPathRule())->isValidList($value));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function validListProvider(): iterable
    {
        yield 'an empty list' => [[]];
        yield 'a list of valid paths' => [['manufacturer', 'manufacturer.media']];
    }

    #[DataProvider('invalidListProvider')]
    #[TestDox('rejects $_dataName as a list')]
    public function testRejectsAValueThatIsNotAListOfValidPaths(mixed $value): void
    {
        static::assertFalse((new RootAssociationPathRule())->isValidList($value));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidListProvider(): iterable
    {
        yield 'null' => [null];
        yield 'a string' => ['manufacturer'];
        yield 'a string-keyed map' => [['a' => 'manufacturer']];
        yield 'a list with a non-string entry' => [['manufacturer', 1]];
        yield 'a list with a malformed entry' => [['manufacturer', 'media.']];
    }

    #[DataProvider('schemaSampleProvider')]
    #[TestDox('publishes a schema pattern that agrees with the rule on $_dataName')]
    public function testSchemaPatternAgreesWithTheRule(string $path, bool $valid): void
    {
        static::assertSame($valid, (new RootAssociationPathRule())->isValidPath($path));
        static::assertSame($valid ? 1 : 0, preg_match('/' . RootAssociationPathRule::SCHEMA_PATTERN . '/', $path));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function schemaSampleProvider(): iterable
    {
        yield 'a nested path' => ['manufacturer.media', true];
        yield 'an empty middle segment' => ['manufacturer..media', false];
        yield 'a leading dot' => ['.manufacturer', false];
    }
}
