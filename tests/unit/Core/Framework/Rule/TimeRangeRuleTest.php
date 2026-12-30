<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Rule;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\RuleScope;
use Shopware\Core\Framework\Rule\TimeRangeRule;
use Shopware\Core\Test\Assert\Serialization;
use Symfony\Component\Validator\Validation;

/**
 * @internal
 */
#[Package('fundamentals@after-sales')]
#[CoversClass(TimeRangeRule::class)]
class TimeRangeRuleTest extends TestCase
{
    /**
     * @param 'fromTime'|'toTime' $field
     */
    #[DataProvider('timeFieldProvider')]
    public function testTimeWithATrailingNewlineIsRejected(string $field): void
    {
        $violations = Validation::createValidator()->validate("12:00\n", (new TimeRangeRule())->getConstraints()[$field]);

        static::assertCount(1, $violations);
    }

    public static function timeFieldProvider(): \Generator
    {
        yield 'from time' => ['fromTime'];
        yield 'to time' => ['toTime'];
    }

    public function testIfOnSameDayInTimeRangeMatches(): void
    {
        $rule = new TimeRangeRule();

        $rule->assign(['fromTime' => '00:00', 'toTime' => '12:00']);

        $ruleScope = static::createStub(RuleScope::class);
        $ruleScope->method('getCurrentTime')->willReturn(new \DateTimeImmutable('12:00'));

        $match = $rule->match($ruleScope);

        static::assertTrue($match);
    }

    public function testIfOnSameDayInTimeRangeWithTimezoneMatches(): void
    {
        $rule = new TimeRangeRule();

        $rule->assign(['fromTime' => '00:00', 'toTime' => '12:00', 'timezone' => 'Europe/Berlin']);

        $ruleScope = static::createStub(RuleScope::class);
        $ruleScope->method('getCurrentTime')->willReturn(new \DateTimeImmutable('12:00', new \DateTimeZone('Europe/Berlin')));

        $match = $rule->match($ruleScope);

        static::assertTrue($match);
    }

    public function testIfOnSameDayOutOfTimeRangeMatches(): void
    {
        $rule = new TimeRangeRule();

        $rule->assign(['fromTime' => '00:00', 'toTime' => '12:00']);

        $ruleScope = static::createStub(RuleScope::class);
        $ruleScope->method('getCurrentTime')->willReturn(new \DateTimeImmutable('12:01'));

        $match = $rule->match($ruleScope);

        static::assertFalse($match);
    }

    public function testIfOnSameDayOutOfTimeRangeWithTimezoneMatches(): void
    {
        $rule = new TimeRangeRule();

        $rule->assign(['fromTime' => '00:00', 'toTime' => '12:00', 'timezone' => 'Europe/Berlin']);

        $ruleScope = static::createStub(RuleScope::class);
        $ruleScope->method('getCurrentTime')->willReturn(new \DateTimeImmutable('12:01', new \DateTimeZone('Europe/Berlin')));

        $match = $rule->match($ruleScope);

        static::assertFalse($match);
    }

    public function testIfOnSameDayInTimeRangeWithDifferentTimezonesAndCurrentOffsetMatches(): void
    {
        $rule = new TimeRangeRule();

        // Convert the exact instant returned by getCurrentTime() into Berlin to derive toTime.
        // This guarantees the mocked UTC time falls inside [00:00, toTime] in Europe/Berlin,
        // regardless of DST (UTC+1 winter / UTC+2 summer).
        $now = new \DateTimeImmutable('12:00', new \DateTimeZone('UTC'));
        $toTime = $now->setTimezone(new \DateTimeZone('Europe/Berlin'))->modify('+1 hour')->format('H:i');

        $rule->assign(['fromTime' => '00:00', 'toTime' => $toTime, 'timezone' => 'Europe/Berlin']);

        $ruleScope = static::createStub(RuleScope::class);
        $ruleScope->method('getCurrentTime')->willReturn($now);

        static::assertTrue($rule->match($ruleScope));
    }

    public function testIfOnSameDayOutOfTimeRangeWithDifferentTimezonesAndCurrentOffsetMatches(): void
    {
        $rule = new TimeRangeRule();

        // toTime is one hour before the local Berlin equivalent of 12:00 UTC,
        // so the mocked UTC time falls outside [00:00, toTime] in Europe/Berlin.
        $now = new \DateTimeImmutable('12:00', new \DateTimeZone('UTC'));
        $toTime = $now->setTimezone(new \DateTimeZone('Europe/Berlin'))->modify('-1 hour')->format('H:i');

        $rule->assign(['fromTime' => '00:00', 'toTime' => $toTime, 'timezone' => 'Europe/Berlin']);

        $ruleScope = static::createStub(RuleScope::class);
        $ruleScope->method('getCurrentTime')->willReturn($now);

        static::assertFalse($rule->match($ruleScope));
    }

    public function testIfToTimeIsSmallerThanFromTimeMatchesCorrect(): void
    {
        $rule = new TimeRangeRule();

        $rule->assign(['fromTime' => '23:00', 'toTime' => '22:00']);

        $ruleScope = static::createStub(RuleScope::class);
        $ruleScope->method('getCurrentTime')->willReturn(new \DateTimeImmutable('23:00'));

        $match = $rule->match($ruleScope);

        static::assertFalse($match);
    }

    public function testBeforeEdgeToNextDayConditionMatchesCorrect(): void
    {
        $rule = new TimeRangeRule();

        $rule->assign(['fromTime' => '23:00', 'toTime' => '22:00']);

        $ruleScope = static::createStub(RuleScope::class);
        $ruleScope->method('getCurrentTime')->willReturn(new \DateTimeImmutable('22:59'));

        $match = $rule->match($ruleScope);

        static::assertFalse($match);
    }

    public function testOnNextDayConditionMatchesCorrect(): void
    {
        $rule = new TimeRangeRule();

        $rule->assign(['fromTime' => '23:00', 'toTime' => '22:00']);

        $ruleScope = static::createStub(RuleScope::class);
        $ruleScope->method('getCurrentTime')->willReturn(new \DateTimeImmutable('02:46'));

        $match = $rule->match($ruleScope);

        static::assertTrue($match);
    }

    public function testStoredPayloadMatchesInItsTimezone(): void
    {
        $payload = "O:42:\"Shopware\\Core\\Framework\\Rule\\TimeRangeRule\":6:{s:13:\"\0*\0extensions\";a:0:{}s:8:\"\0*\0_name\";s:9:\"timeRange\";s:11:\"\0*\0fromTime\";s:5:\"08:00\";s:9:\"\0*\0toTime\";s:5:\"12:00\";s:11:\"\0*\0timezone\";s:13:\"Europe/Berlin\";s:62:\"\0Shopware\\Core\\Framework\\Rule\\TimeRangeRule\0validationTurnover\";b:0;}";
        $rule = Serialization::assertUnserializedInstanceOf(TimeRangeRule::class, $payload);

        $ruleScope = static::createStub(RuleScope::class);
        $ruleScope->method('getCurrentTime')->willReturn(new \DateTimeImmutable('2024-01-01 07:30:00', new \DateTimeZone('UTC')));

        static::assertTrue($rule->match($ruleScope));
    }

    public function testConfigDescribesExactlyTheValidatedFields(): void
    {
        $rule = new TimeRangeRule();
        $config = $rule->getConfig()->getData();

        static::assertNull($config['operatorSet']);
        static::assertEqualsCanonicalizing(array_keys($rule->getConstraints()), array_keys($config['fields']));
    }
}
