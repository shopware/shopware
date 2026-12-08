<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Checkout\Cart\Promotion\Cart;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Promotion\Cart\PromotionPersonaRule;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\RuleScope;
use Shopware\Core\Test\Stub\Rule\FalseRule;
use Shopware\Core\Test\Stub\Rule\TrueRule;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(PromotionPersonaRule::class)]
class PromotionPersonaRuleTest extends TestCase
{
    #[DataProvider('cases')]
    public function testRuleLogic(PromotionPersonaRule $rule, bool $matching): void
    {
        static::assertSame($matching, $rule->match(static::createStub(RuleScope::class)));
    }

    public static function cases(): \Generator
    {
        yield 'no rules' => [new PromotionPersonaRule(), false];
        yield 'only false rules' => [new PromotionPersonaRule([new FalseRule()]), false];
        yield 'one true rule' => [new PromotionPersonaRule([new FalseRule(), new TrueRule()]), true];
    }

    public function testRuleNameIsStillTheSame(): void
    {
        static::assertSame('promotionPersona', (new PromotionPersonaRule())->getName());
    }
}
