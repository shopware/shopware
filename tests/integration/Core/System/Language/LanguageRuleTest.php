<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\System\Language;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Rule\Aggregate\RuleCondition\RuleConditionCollection;
use Shopware\Core\Content\Rule\RuleCollection;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Rule\Rule;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Language\Rule\LanguageRule;
use Shopware\Core\Test\Assert\WriteViolations;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * @internal
 */
#[Package('fundamentals@discovery')]
class LanguageRuleTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    /**
     * @var EntityRepository<RuleCollection>
     */
    private EntityRepository $ruleRepository;

    /**
     * @var EntityRepository<RuleConditionCollection>
     */
    private EntityRepository $conditionRepository;

    private Context $context;

    protected function setUp(): void
    {
        $this->ruleRepository = static::getContainer()->get('rule.repository');
        $this->conditionRepository = static::getContainer()->get('rule_condition.repository');
        $this->context = Context::createDefaultContext();
    }

    public function testValidateWithMissingParameters(): void
    {
        WriteViolations::assertRejectedAt([
            '/0/value/languageIds' => NotBlank::IS_BLANK_ERROR,
            '/0/value/operator' => NotBlank::IS_BLANK_ERROR,
        ], fn () => $this->createCondition());
    }

    public function testIfRuleIsConsistent(): void
    {
        $ruleId = Uuid::randomHex();
        $this->ruleRepository->create(
            [['id' => $ruleId, 'name' => 'Demo rule', 'priority' => 1]],
            Context::createDefaultContext()
        );

        $id = Uuid::randomHex();
        $this->createCondition(
            ['operator' => Rule::OPERATOR_EQ, 'languageIds' => [Uuid::randomHex(), Uuid::randomHex()]],
            $id,
            $ruleId
        );

        static::assertNotNull($this->conditionRepository->search(new Criteria([$id]), $this->context)->getEntities()->get($id));
    }

    /**
     * @param array{operator: string, languageIds: list<string>}|null $value
     */
    private function createCondition(?array $value = null, ?string $id = null, ?string $ruleId = null): void
    {
        $this->conditionRepository->create([
            [
                'id' => $id,
                'type' => (new LanguageRule())->getName(),
                'ruleId' => $ruleId ?? Uuid::randomHex(),
                'value' => $value,
            ],
        ], $this->context);
    }
}
