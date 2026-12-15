<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Checkout\Customer\Rule;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Customer\Rule\DaysSinceLastLoginRule;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Assert\WriteViolations;
use Symfony\Component\Validator\Constraints\AtLeastOneOf;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Type;

/**
 * @internal
 */
#[Package('fundamentals@after-sales')]
#[Group('rules')]
class DaysSinceLastLoginRuleTest extends TestCase
{
    use IntegrationTestBehaviour;

    private DaysSinceLastLoginRule $rule;

    protected function setUp(): void
    {
        $this->rule = new DaysSinceLastLoginRule();
    }

    public function testValidateWithMissingParameters(): void
    {
        WriteViolations::assertRejectedAt(
            [
                '/0/value/operator' => NotBlank::IS_BLANK_ERROR,
                '/0/value/daysPassed' => NotBlank::IS_BLANK_ERROR,
            ],
            fn () => static::getContainer()->get('rule_condition.repository')->create([
                [
                    'type' => $this->rule->getName(),
                    'ruleId' => Uuid::randomHex(),
                ],
            ], Context::createDefaultContext())
        );
    }

    public function testValidateWithIllegalParameters(): void
    {
        WriteViolations::assertRejectedAt(
            [
                '/0/value/operator' => Choice::NO_SUCH_CHOICE_ERROR,
                '/0/value/daysPassed' => [NotBlank::IS_BLANK_ERROR, Feature::isActive('v6.8.0.0') ? AtLeastOneOf::AT_LEAST_ONE_OF_ERROR : Type::INVALID_TYPE_ERROR],
            ],
            fn () => static::getContainer()->get('rule_condition.repository')->create([
                [
                    'type' => $this->rule->getName(),
                    'ruleId' => Uuid::randomHex(),
                    'value' => ['operator' => 'foo', 'daysPassed' => false],
                ],
            ], Context::createDefaultContext())
        );
    }
}
