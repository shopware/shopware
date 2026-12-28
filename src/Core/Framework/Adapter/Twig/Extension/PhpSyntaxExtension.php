<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Twig\Extension;

use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Adapter\Twig\NodeVisitor\MacroCallNodeVisitor;
use Shopware\Core\Framework\Adapter\Twig\TokenParser\MacroOverrideTokenParserMacro;
use Shopware\Core\Framework\Adapter\Twig\TokenParser\ReturnNodeTokenParser;
use Shopware\Core\Framework\Adapter\Twig\TokenParser\SwMacroFunctionTokenParser;
use Shopware\Core\Framework\DataAbstractionLayer\FieldVisibility;
use Shopware\Core\Framework\Deprecation\BCChange\BecomesInternal;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Script\Facade\ArrayFacade;
use Shopware\Core\Framework\Util\Hasher;
use Squirrel\TwigPhpSyntax\ExpressionParser\BinaryOperatorExpressionParser;
use Squirrel\TwigPhpSyntax\Operator\NotSameAsBinary;
use Squirrel\TwigPhpSyntax\Operator\SameAsBinary;
use Squirrel\TwigPhpSyntax\Test\ArrayTest;
use Squirrel\TwigPhpSyntax\Test\BooleanTest;
use Squirrel\TwigPhpSyntax\Test\CallableTest;
use Squirrel\TwigPhpSyntax\Test\FalseTest;
use Squirrel\TwigPhpSyntax\Test\FloatTest;
use Squirrel\TwigPhpSyntax\Test\IntegerTest;
use Squirrel\TwigPhpSyntax\Test\ObjectTest;
use Squirrel\TwigPhpSyntax\Test\ScalarTest;
use Squirrel\TwigPhpSyntax\Test\StringTest;
use Squirrel\TwigPhpSyntax\Test\TrueTest;
use Squirrel\TwigPhpSyntax\TokenParser\BreakTokenParser;
use Squirrel\TwigPhpSyntax\TokenParser\ContinueTokenParser;
use Squirrel\TwigPhpSyntax\TokenParser\ForeachTokenParser;
use Twig\Extension\AbstractExtension;
use Twig\Node\Expression\Binary\AndBinary;
use Twig\Node\Expression\Binary\OrBinary;
use Twig\TokenParser\AbstractTokenParser;
use Twig\TwigFilter;
use Twig\TwigFunction;
use Twig\TwigTest;

#[Package('framework')]
#[BecomesInternal(version: 'v6.8.0')] // Class should be renamed after that, as it is no longer only about PHP syntax
class PhpSyntaxExtension extends AbstractExtension
{
    /**
     * @return list<AbstractTokenParser>
     */
    public function getTokenParsers(): array
    {
        return [
            new ForeachTokenParser(),
            new BreakTokenParser(),
            new ContinueTokenParser(),
            new ReturnNodeTokenParser(),
            new SwMacroFunctionTokenParser(),
            new MacroOverrideTokenParserMacro(), /** @deprecated tag:v6.8.0 - Will be removed use `sw_macro_function` instead of macro in app scripts */
        ];
    }

    /**
     * @return list<MacroCallNodeVisitor>
     */
    public function getNodeVisitors(): array
    {
        return [new MacroCallNodeVisitor()];
    }

    /**
     * @return TwigFilter[]
     */
    public function getFilters()
    {
        return [
            new TwigFilter('intval', function (mixed $var): int {
                if (\is_int($var)) {
                    return $var;
                }

                $var = $this->validateType($var);

                return (int) $var;
            }),
            new TwigFilter('floatval', function (mixed $var): float {
                if (\is_float($var)) {
                    return $var;
                }

                $var = $this->validateType($var);

                return (float) $var;
            }),
            new TwigFilter('strval', function (mixed $var): string {
                if (\is_string($var)) {
                    return $var;
                }

                $var = $this->validateType($var);

                return (string) $var;
            }),
            new TwigFilter('boolval', function (mixed $var): bool {
                if (\is_bool($var)) {
                    return $var;
                }

                $var = $this->validateType($var);

                return (bool) $var;
            }),
            new TwigFilter(
                'json_encode',
                /**
                 * @param int<1, max> $depth
                 */
                static function (mixed $var, int $options = 0, $depth = 512): string|false {
                    try {
                        FieldVisibility::$isInTwigRenderingContext = true;

                        return json_encode($var, $options | \JSON_PRESERVE_ZERO_FRACTION, $depth);
                    } finally {
                        FieldVisibility::$isInTwigRenderingContext = false;
                    }
                }
            ),
            new TwigFilter('md5', fn (mixed $var): string => $this->hashValue($var, 'md5')),
            new TwigFilter('sha256', fn (mixed $var): string => $this->hashValue($var, 'sha256')),
        ];
    }

    /**
     * @return TwigFunction[]
     */
    public function getFunctions()
    {
        return [
            new TwigFunction('array', $this->createArray(...)),
            new TwigFunction('version_compare', version_compare(...)),
        ];
    }

    /**
     * @param array<array-key, mixed> $array
     */
    public function createArray(array $array): ArrayFacade
    {
        return new ArrayFacade($array);
    }

    /**
     * @return list<TwigTest>
     */
    public function getTests(): array
    {
        return [
            // adds test: "var is true"
            new TwigTest('true', null, ['node_class' => TrueTest::class]),
            // adds test: "var is false"
            new TwigTest('false', null, ['node_class' => FalseTest::class]),
            // adds test: "var is array"
            new TwigTest('array', null, ['node_class' => ArrayTest::class]),
            // adds test: "var is bool" / "var is boolean"
            new TwigTest('bool', null, ['node_class' => BooleanTest::class]),
            new TwigTest('boolean', null, ['node_class' => BooleanTest::class]),
            // adds test: "var is callable"
            new TwigTest('callable', null, ['node_class' => CallableTest::class]),
            // adds test: "var is float"
            new TwigTest('float', null, ['node_class' => FloatTest::class]),
            // adds test: "var is int" / "var is integer"
            new TwigTest('int', null, ['node_class' => IntegerTest::class]),
            new TwigTest('integer', null, ['node_class' => IntegerTest::class]),
            // adds test: "var is object"
            new TwigTest('object', null, ['node_class' => ObjectTest::class]),
            // adds test: "var is scalar"
            new TwigTest('scalar', null, ['node_class' => ScalarTest::class]),
            // adds test: "var is string"
            new TwigTest('string', null, ['node_class' => StringTest::class]),
        ];
    }

    /**
     * @return list<array<string, array<string, string|int>>>
     */
    public function getOperators(): array
    {
        return [
            [],
            [],
        ];
    }

    /**
     * @return list<BinaryOperatorExpressionParser>
     */
    public function getExpressionParsers(): array
    {
        return [
            new BinaryOperatorExpressionParser(OrBinary::class, '||', 10),
            new BinaryOperatorExpressionParser(AndBinary::class, '&&', 15),
            new BinaryOperatorExpressionParser(SameAsBinary::class, '===', 20),
            new BinaryOperatorExpressionParser(NotSameAsBinary::class, '!==', 20),
        ];
    }

    private function hashValue(mixed $var, string $algorithm): string
    {
        if (\is_array($var)) {
            try {
                $var = \json_encode($var, \JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw AdapterException::invalidArgument(\sprintf('The %s filter failed to encode array input: %s', $algorithm, $e->getMessage()));
            }
        }

        if (!\is_string($var)) {
            throw AdapterException::invalidArgument(
                \sprintf('The %s filter expects a string or array as input, %s given', $algorithm, get_debug_type($var))
            );
        }

        return Hasher::hash($var, $algorithm);
    }

    /**
     * @param string|int|float|bool|null $var
     *
     * @return string|int|float|bool|null
     */
    private function validateType($var)
    {
        if (\is_object($var) && \method_exists($var, '__toString')) {
            return $var->__toString();
        }

        if (!\is_scalar($var) && $var !== null) {
            throw AdapterException::invalidArgument(
                \sprintf('Non-scalar value given to intval/floatval/strval/boolval filter, %s given', $var::class)
            );
        }

        return $var;
    }
}
