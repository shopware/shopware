<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Rule;

use Shopware\Core\Framework\Deprecation\BCChange\BecomesFinal;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\Constraint\ArrayOfType;
use Shopware\Core\Framework\Validation\Constraint\ArrayOfUuid;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\AtLeastOneOf;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Collection;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Type;

#[Package('fundamentals@after-sales')]
#[BecomesFinal(version: 'v6.8.0')]
class RuleConstraints
{
    /**
     * @return list<Constraint>
     */
    public static function float(): array
    {
        if (Feature::isActive('v6.8.0.0')) {
            return [new NotBlank(), new AtLeastOneOf([new Type('float'), new Type('int')])];
        }

        return [new NotBlank(), new Type('numeric')];
    }

    /**
     * @return list<Constraint>
     */
    public static function int(): array
    {
        return [new NotBlank(), new Type('int')];
    }

    /**
     * @return list<Constraint>
     */
    public static function string(): array
    {
        return [new NotBlank(), new Type('string')];
    }

    /**
     * @return list<Constraint>
     */
    public static function stringArray(): array
    {
        return [new NotBlank(), new ArrayOfType('string')];
    }

    /**
     * @return list<Constraint>
     */
    public static function bool(bool $notNull = false): array
    {
        $constraint = [];

        if ($notNull) {
            $constraint[] = new NotNull();
        }

        $constraint[] = new Type('bool');

        return $constraint;
    }

    /**
     * @return list<Constraint>
     */
    public static function uuids(): array
    {
        return [new NotBlank(), new ArrayOfUuid()];
    }

    /**
     * @return list<Constraint>
     */
    public static function date(): array
    {
        return [new NotBlank(), new Type('string')];
    }

    /**
     * @return list<Constraint>
     */
    public static function datetime(): array
    {
        return [new NotBlank(), new Type('string')];
    }

    /**
     * @return list<Constraint>
     */
    public static function dateBetween(): array
    {
        return [
            new NotBlank(),
            new Collection(
                fields: [
                    'from' => [new NotBlank(), new Type('string')],
                    'to' => [new NotBlank(), new Type('string')],
                ],
                allowExtraFields: false,
                allowMissingFields: false,
            ),
        ];
    }

    /**
     * @param list<string> $choices
     *
     * @return list<Constraint>
     */
    public static function choice(array $choices): array
    {
        return [new NotBlank(), new Choice(choices: $choices)];
    }

    /**
     * @return list<Constraint>
     */
    public static function numericOperators(bool $emptyAllowed = true): array
    {
        $operators = [
            Rule::OPERATOR_EQ,
            Rule::OPERATOR_LTE,
            Rule::OPERATOR_GTE,
            Rule::OPERATOR_NEQ,
            Rule::OPERATOR_GT,
            Rule::OPERATOR_LT,
        ];

        if ($emptyAllowed) {
            $operators[] = Rule::OPERATOR_EMPTY;
        }

        return [
            new NotBlank(),
            new Choice(choices: $operators),
        ];
    }

    /**
     * @return list<Constraint>
     */
    public static function stringOperators(bool $emptyAllowed = true): array
    {
        $operators = [
            Rule::OPERATOR_EQ,
            Rule::OPERATOR_NEQ,
        ];

        if ($emptyAllowed) {
            $operators[] = Rule::OPERATOR_EMPTY;
        }

        return [
            new NotBlank(),
            new Choice(choices: $operators),
        ];
    }

    /**
     * @return list<Constraint>
     */
    public static function uuidOperators(bool $emptyAllowed = true): array
    {
        $operators = [
            Rule::OPERATOR_EQ,
            Rule::OPERATOR_NEQ,
        ];

        if ($emptyAllowed) {
            $operators[] = Rule::OPERATOR_EMPTY;
        }

        return [
            new NotBlank(),
            new Choice(choices: $operators),
        ];
    }

    /**
     * @return list<Constraint>
     */
    public static function dateOperators(bool $emptyAllowed = true): array
    {
        $operators = [
            Rule::OPERATOR_BETWEEN,
            Rule::OPERATOR_NEQ,
            Rule::OPERATOR_GTE,
            Rule::OPERATOR_LTE,
            Rule::OPERATOR_EQ,
            Rule::OPERATOR_GT,
            Rule::OPERATOR_LT,
        ];

        if ($emptyAllowed) {
            $operators[] = Rule::OPERATOR_EMPTY;
        }

        return [
            new NotBlank(),
            new Choice(choices: $operators),
        ];
    }

    /**
     * @return list<Constraint>
     */
    public static function datetimeOperators(bool $emptyAllowed = true): array
    {
        return self::dateOperators($emptyAllowed);
    }
}
