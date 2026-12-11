<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\ContentSystem\Mapping\Inline;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Element\Context\ConsumerScope;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingMetadata;
use Shopware\Core\Framework\ContentSystem\Mapping\Inline\InlineMappingToken;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(InlineMappingMetadata::class)]
class InlineMappingMetadataTest extends TestCase
{
    public function testReturnsOnlyTheRequestedElementsPropertyTokens(): void
    {
        $first = new InlineMappingToken('product.name', '{{map:product.name}}', 0);
        $second = new InlineMappingToken('product.description', '{{map:product.description}}', 25);
        $metadata = new InlineMappingMetadata([
            'element-1' => ['text' => [$first, $second], 'title' => [$second]],
            'element-2' => ['text' => [$second]],
        ]);

        static::assertSame([$first, $second], $metadata->tokensFor('element-1', 'text'));
        static::assertSame([$second], $metadata->tokensFor('element-1', 'title'));
        static::assertSame([$second], $metadata->tokensFor('element-2', 'text'));
        static::assertSame([], $metadata->tokensFor('missing-element', 'text'));
        static::assertSame([], $metadata->tokensFor('element-1', 'missing-property'));
        static::assertSame([], (new InlineMappingMetadata())->tokensFor('element-1', 'text'));
    }

    #[DataProvider('itemTokenCases')]
    public function testTellsWhetherAnElementHoldsAResolvableItemToken(InlineMappingToken $token, bool $expected): void
    {
        $rootToken = new InlineMappingToken('product.name', '{{map:product.name}}', 0);
        $metadata = new InlineMappingMetadata(['element-1' => ['title' => [$rootToken], 'text' => [$rootToken, $token]]]);

        static::assertSame($expected, $metadata->hasItemTokens('element-1'));
        static::assertFalse($metadata->hasItemTokens('element-2'));
    }

    /**
     * @return iterable<string, array{InlineMappingToken, bool}>
     */
    public static function itemTokenCases(): iterable
    {
        yield 'a well-formed item token in text counts' => [new InlineMappingToken('product.name', '{{map:item@product.name}}', 25, scope: ConsumerScope::Item), true];
        yield 'root tokens alone do not count' => [new InlineMappingToken('product.name', '{{map:product.name}}', 25), false];
        yield 'a malformed item token does not count' => [new InlineMappingToken('product', '{{map:item@product}}', 25, malformed: true, scope: ConsumerScope::Item), false];
        yield 'an item token inside markup does not count' => [new InlineMappingToken('product.name', '{{map:item@product.name}}', 25, insideMarkup: true, scope: ConsumerScope::Item), false];
    }
}
