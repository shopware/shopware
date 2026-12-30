<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Rule;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\RuleScope;
use Shopware\Core\Framework\Rule\WeekdayRule;
use Shopware\Core\Test\Assert\Serialization;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('fundamentals@after-sales')]
#[CoversClass(WeekdayRule::class)]
class WeekdayRuleTest extends TestCase
{
    public function testMatchForCurrentDay(): void
    {
        $rule = new WeekdayRule();
        $rule->assign([
            'operator' => WeekdayRule::OPERATOR_EQ,
            'dayOfWeek' => (int) date('N'),
        ]);

        $ruleScope = static::createStub(RuleScope::class);
        $ruleScope->method('getCurrentTime')->willReturn(new \DateTimeImmutable());
        $match = $rule->match($ruleScope);

        static::assertTrue($match);
    }

    public function testMatchForYesterday(): void
    {
        $rule = new WeekdayRule();
        $rule->assign([
            'operator' => WeekdayRule::OPERATOR_EQ,
            'dayOfWeek' => (int) (new \DateTime())->modify('-1 day')->format('N'),
        ]);

        $ruleScope = static::createStub(RuleScope::class);
        $ruleScope->method('getCurrentTime')->willReturn(new \DateTimeImmutable());
        $match = $rule->match($ruleScope);

        static::assertFalse($match);
    }

    public function testMatchWithNotEqualsOperator(): void
    {
        $rule = new WeekdayRule();
        $rule->assign([
            'operator' => WeekdayRule::OPERATOR_NEQ,
            'dayOfWeek' => (int) date('N'),
        ]);

        $ruleScope = static::createStub(RuleScope::class);
        $ruleScope->method('getCurrentTime')->willReturn(new \DateTimeImmutable());
        $match = $rule->match($ruleScope);

        static::assertFalse($match);
    }

    public function testStoredPayloadWithoutTimezoneMatches(): void
    {
        $payload = "O:40:\"Shopware\\Core\\Framework\\Rule\\WeekdayRule\":4:{s:13:\"\0*\0extensions\";a:0:{}s:8:\"\0*\0_name\";s:9:\"dayOfWeek\";s:11:\"\0*\0operator\";s:1:\"=\";s:12:\"\0*\0dayOfWeek\";i:1;}";
        $rule = Serialization::assertUnserializedInstanceOf(WeekdayRule::class, $payload);

        $ruleScope = static::createStub(RuleScope::class);
        $ruleScope->method('getCurrentTime')->willReturn(new \DateTimeImmutable('2024-01-01 12:00:00', new \DateTimeZone('UTC')));

        static::assertTrue($rule->match($ruleScope));
    }

    #[DataProvider('timezoneProvider')]
    public function testMatchesWeekdayInTimezone(string $utcTime, int $dayOfWeek, ?string $timezone, bool $expected): void
    {
        $rule = new WeekdayRule();
        $rule->assign([
            'operator' => WeekdayRule::OPERATOR_EQ,
            'dayOfWeek' => $dayOfWeek,
            'timezone' => $timezone,
        ]);

        $ruleScope = static::createStub(RuleScope::class);
        $ruleScope->method('getCurrentTime')->willReturn(new \DateTimeImmutable($utcTime, new \DateTimeZone('UTC')));

        static::assertSame($expected, $rule->match($ruleScope));
    }

    public static function timezoneProvider(): \Generator
    {
        yield 'monday night in UTC is already tuesday in Berlin' => ['2024-01-01 23:30:00', 2, 'Europe/Berlin', true];
        yield 'monday night in UTC is no longer monday in Berlin' => ['2024-01-01 23:30:00', 1, 'Europe/Berlin', false];
        yield 'early tuesday in UTC is still monday in New York' => ['2024-01-02 01:00:00', 1, 'America/New_York', true];
        yield 'without a timezone the scope time decides' => ['2024-01-01 23:30:00', 1, null, true];
    }

    public function testUnknownTimezoneIsRejected(): void
    {
        $violations = Validation::createValidator()->validate('Europe/Atlantis', (new WeekdayRule())->getConstraints()['timezone']);

        static::assertCount(1, $violations);
    }

    public function testConfigDescribesExactlyTheValidatedFields(): void
    {
        $rule = new WeekdayRule();
        $config = $rule->getConfig()->getData();

        static::assertNotNull($config['operatorSet']);
        static::assertEqualsCanonicalizing(array_keys($rule->getConstraints()), ['operator', ...array_keys($config['fields'])]);
    }
}
