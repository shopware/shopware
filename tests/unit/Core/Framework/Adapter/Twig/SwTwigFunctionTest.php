<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Adapter\Twig\SecurityExtension;
use Shopware\Core\Framework\Adapter\Twig\SwTwigFunction;
use Shopware\Core\Framework\Adapter\Twig\TwigEnvironment;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Struct\Collection;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\Test\Generator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\String\ByteString;
use Symfony\Component\String\UnicodeString;
use Twig\Environment;
use Twig\Error\RuntimeError;
use Twig\Loader\ArrayLoader;
use Twig\Source;
use Twig\Template;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SwTwigFunction::class)]
class SwTwigFunctionTest extends TestCase
{
    private Stub&Environment $environment;

    protected function setUp(): void
    {
        $this->environment = static::createStub(Environment::class);
    }

    /**
     * @param object{value: string} $object
     */
    #[DataProvider('constructorCalls')]
    public function testTemplatesCannotReinitializeObjects(object $object, string $template): void
    {
        $twig = new TwigEnvironment(new ArrayLoader(['test' => $template]));

        try {
            $twig->render('test', ['object' => $object]);
            static::fail('Calling a constructor from Twig must be rejected');
        } catch (RuntimeError $exception) {
            $previous = $exception->getPrevious();
            static::assertInstanceOf(AdapterException::class, $previous);
            static::assertSame(AdapterException::TWIG_METHOD_CALL_NOT_ALLOWED, $previous->getErrorCode());
            static::assertSame('original', $object->value);
        }
    }

    /**
     * @return \Generator<string, array{object{value: string}, string}>
     */
    public static function constructorCalls(): \Generator
    {
        $object = new class {
            public function __construct(public string $value = 'original')
            {
            }
        };
        $struct = new class extends Struct {
            public function __construct(public string $value = 'original')
            {
            }
        };

        yield 'ordinary object constructor' => [$object, '{% do object.__construct(\'changed\') %}'];
        yield 'struct shortcut constructor' => [$struct, '{% do object.__construct(\'changed\') %}'];
        yield 'constructor name is case insensitive' => [clone $object, '{% do object.__CONSTRUCT(\'changed\') %}'];
        yield 'attribute function constructor' => [clone $struct, '{% do attribute(object, \'__construct\', [\'changed\']) %}'];
    }

    public function testConstructorNamedArrayKeysRemainReadable(): void
    {
        $twig = new TwigEnvironment(new ArrayLoader([
            'test' => '{% if data[\'__construct\'] is defined %}{{ data[\'__construct\'] }}{% endif %}|{% if wrapper[\'__construct\'] is defined %}{{ wrapper[\'__construct\'] }}{% endif %}',
        ]));

        static::assertSame('value|value', $twig->render('test', [
            'data' => new ArrayStruct(['__construct' => 'value']),
            'wrapper' => new \ArrayObject(['__construct' => 'value']),
        ]));
    }

    public function testOrdinaryArrayStructCallsDoNotBypassConstructorRestrictions(): void
    {
        $twig = new TwigEnvironment(new ArrayLoader([
            'test' => '{{ object.get("value") }}{{ object.get("value") }}{% do object.__CONSTRUCT({"value": "changed"}) %}',
        ]));
        $object = new ArrayStruct(['value' => 'original']);

        try {
            $twig->render('test', ['object' => $object]);
            static::fail('The constructor must remain forbidden after ordinary method calls');
        } catch (RuntimeError $exception) {
            $previous = $exception->getPrevious();
            static::assertInstanceOf(AdapterException::class, $previous);
            static::assertSame(AdapterException::TWIG_METHOD_CALL_NOT_ALLOWED, $previous->getErrorCode());
            static::assertSame('original', $object->get('value'));
        }
    }

    public function testNestedAdapterExceptionDoesNotRetryTheOuterMethod(): void
    {
        $twig = new TwigEnvironment(new ArrayLoader());
        $twig->addExtension(new SecurityExtension([]));
        $object = new class extends Struct {
            public int $calls = 0;

            public function run(Environment $environment): void
            {
                ++$this->calls;
                $environment->getExtension(SecurityExtension::class)->guardCallback('strtoupper');
            }
        };

        $this->expectExceptionObject(AdapterException::securityFunctionNotAllowed('strtoupper'));

        try {
            SwTwigFunction::getAttribute($twig, new Source('', 'test'), $object, 'run', [$twig], Template::METHOD_CALL);
        } finally {
            static::assertSame(1, $object->calls);
        }
    }

    #[DataProvider('restrictedObjectMethods')]
    public function testTemplatesCannotCallRestrictedObjectMethods(string $template, object $object, string $method): void
    {
        $twig = new TwigEnvironment(new ArrayLoader(['test' => $template]));

        try {
            $twig->render('test', ['object' => $object]);
            static::fail('The restricted method must not run');
        } catch (RuntimeError $exception) {
            $previous = $exception->getPrevious();
            static::assertInstanceOf(AdapterException::class, $previous);
            static::assertSame(AdapterException::TWIG_METHOD_CALL_NOT_ALLOWED, $previous->getErrorCode());
            static::assertStringContainsString($method, $previous->getMessage());
        }
    }

    /**
     * @return \Generator<string, array{string, object, string}>
     */
    public static function restrictedObjectMethods(): \Generator
    {
        yield 'explicit closure invocation' => ['{{ (value => value).__invoke("value") }}', new \stdClass(), '__invoke'];
        yield 'closure factory' => ['{% do (value => value).fromCallable(\'strtoupper\') %}', new \stdClass(), 'fromCallable'];
        yield 'closure bind' => ['{% do (value => value).bind(value => value, object) %}', new \stdClass(), 'bind'];
        yield 'closure bindTo case variant' => ['{% do (value => value).BINDTO(object) %}', new \stdClass(), 'bindTo'];
        yield 'closure call through attribute' => ['{% do attribute(value => value, \'call\', [object]) %}', new \stdClass(), 'call'];
        yield 'iterator legacy restoration' => ['{% do object.unserialize(\'\') %}', new \ArrayIterator(), 'unserialize'];
        yield 'iterator modern restoration' => ['{% do object.__unserialize([]) %}', new \ArrayIterator(), '__unserialize'];
        yield 'inherited iterator restriction' => ['{% do object.__UNSERIALIZE([]) %}', new \RecursiveArrayIterator([]), '__unserialize'];
        yield 'array object legacy restoration' => ['{% do object.unserialize(\'\') %}', new \ArrayObject(), 'unserialize'];
        yield 'array object modern restoration through attribute' => ['{% do attribute(object, \'__unserialize\', [[]]) %}', new \ArrayObject(), '__unserialize'];
        yield 'magic method call despite a matching array key' => ['{% do object.__serialize() %}', new \ArrayObject(['__serialize' => 'value']), '__serialize'];
        yield 'unicode string restoration' => ['{% do object.__unserialize({"string": "changed"}) %}', new UnicodeString('original'), '__unserialize'];
        yield 'byte string restoration through attribute' => ['{% do attribute(object, \'__UNSERIALIZE\', [{"string": "changed"}]) %}', new ByteString('original'), '__unserialize'];
        yield 'iterator sorting with an arrow function' => ['{% do object.uasort((a, b) => a <=> b) %}', new \ArrayIterator(['b', 'a']), 'uasort'];
        yield 'array object sorting with an arrow function' => ['{% do object.uksort((a, b) => a <=> b) %}', new \ArrayObject(['b' => 1, 'a' => 2]), 'uksort'];
        yield 'iterator sorting through attribute' => ['{% do attribute(object, \'UKSORT\', [\'strcmp\']) %}', new \ArrayIterator(['b' => 1, 'a' => 2]), 'uksort'];
        yield 'string replacement with a literal' => ['{{ object.replaceMatches("/b/", "B") }}', new UnicodeString('abc'), 'replaceMatches'];
        yield 'string replacement with an arrow function' => ['{{ object.replaceMatches("/b/", matches => matches[0]|upper) }}', new ByteString('abc'), 'replaceMatches'];
        yield 'overridden method spelling in subclass' => [
            '{% do object.unserialize(\'\') %}',
            new class extends \ArrayObject {
                // @phpstan-ignore method.nameCase, method.nameCase (Deliberately exercise PHP's case-insensitive overrides.)
                public function UNSERIALIZE(string $data): void
                {
                    TestCase::fail('The override must not run');
                }
            },
            'unserialize',
        ];
    }

    #[DataProvider('globalLifecycleMethodCalls')]
    public function testLifecycleMethodsAreDeniedOnAnyClass(string $template, string $method): void
    {
        $twig = new TwigEnvironment(new ArrayLoader(['test' => $template]));
        $object = new TwigLifecycleMethods();

        try {
            $twig->render('test', ['object' => $object]);
            static::fail('The lifecycle method must not run');
        } catch (RuntimeError $exception) {
            $previous = $exception->getPrevious();
            static::assertInstanceOf(AdapterException::class, $previous);
            static::assertSame(AdapterException::twigMethodCallNotAllowed($object::class, $method)->getMessage(), $previous->getMessage());
            static::assertSame(0, $object->calls);
        }
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function globalLifecycleMethodCalls(): \Generator
    {
        yield 'legacy deserialization' => ['{% do object.unserialize("data") %}', 'unserialize'];
        yield 'case insensitive deserialization' => ['{% do object.UNSERIALIZE("data") %}', 'unserialize'];
        yield 'modern deserialization through attribute' => ['{% do attribute(object, "__unserialize", [[]]) %}', '__unserialize'];
        yield 'serialization through property access' => ['{% do object.__serialize %}', '__serialize'];
        yield 'explicit magic forwarding' => ['{% do object.__call("unserialize", ["data"]) %}', '__call'];
        yield 'dynamic magic forwarding' => ['{% do object.__notdeclared() %}', '__notdeclared'];
        yield 'explicit magic getter' => ['{{ object.__get("value") }}', '__get'];
        yield 'explicit string conversion' => ['{{ object.__toString() }}', '__toString'];
        yield 'explicit invocation' => ['{% do object.__invoke() %}', '__invoke'];
        yield 'explicit wakeup' => ['{% do object.__wakeup() %}', '__wakeup'];
        yield 'explicit clone through attribute' => ['{% do attribute(object, "__CLONE") %}', '__clone'];
    }

    public function testTemplatesCanUseArrowCallbacksAndIterate(): void
    {
        $twig = new TwigEnvironment(new ArrayLoader([
            'test' => '{{ stringable }}|{{ [\'world\']|map(value => value|upper)|join }}|{{ collection.map(value => value|upper)|join }}|{% for value in iterator %}{{ value }}{% endfor %}',
        ]));

        static::assertSame('value|WORLD|TEST|ab', $twig->render('test', [
            'stringable' => new TwigLifecycleMethods(),
            'collection' => new
            /**
             * @extends Collection<string>
             */
            class(['test']) extends Collection {},
            'iterator' => new \ArrayIterator(['a', 'b']),
        ]));
    }

    public function testRestrictedMethodNamedArrayKeysRemainReadable(): void
    {
        $twig = new TwigEnvironment(new ArrayLoader([
            'test' => '{% if object[\'unserialize\'] is defined %}{{ object[\'unserialize\'] }}{% endif %}|{{ iterator[\'__unserialize\'] }}|{{ object[\'uasort\'] }}|{{ iterator[\'uksort\'] }}',
        ]));

        static::assertSame('value|value|value|value', $twig->render('test', [
            'object' => new \ArrayObject(['unserialize' => 'value', 'uasort' => 'value']),
            'iterator' => new \ArrayIterator(['__unserialize' => 'value', 'uksort' => 'value']),
        ]));
    }

    public function testMagicMethodNamedArrayKeysRemainReadable(): void
    {
        $twig = new TwigEnvironment(new ArrayLoader([
            'test' => '{{ data["__clone"] }}|{{ data["unserialize"] }}|{{ object.__serialize }}|{{ iterator.__unserialize }}',
        ]));

        static::assertSame('clone|restore|serialize|unserialize', $twig->render('test', [
            'data' => new ArrayStruct(['__clone' => 'clone', 'unserialize' => 'restore']),
            'object' => new \ArrayObject(['__serialize' => 'serialize']),
            'iterator' => new \ArrayIterator(['__unserialize' => 'unserialize']),
        ]));
    }

    #[DataProvider('iteratorComparators')]
    public function testIteratorSortingIsDeniedEvenForAllowedCallbacks(object $iterator, string $method): void
    {
        $twig = new TwigEnvironment(new ArrayLoader());
        $twig->addExtension(new SecurityExtension(['strcmp']));

        $this->expectExceptionObject(AdapterException::twigMethodCallNotAllowed($iterator::class, strtolower($method)));

        SwTwigFunction::getAttribute($twig, new Source('', 'test'), $iterator, $method, ['callback' => 'strcmp'], Template::METHOD_CALL);
    }

    /**
     * @return \Generator<string, array{iterator: object, method: string}>
     */
    public static function iteratorComparators(): \Generator
    {
        // @phpstan-ignore symplify.forbiddenArrayMethodCall (Provider data describes a method call to validate.)
        yield 'iterator values' => ['iterator' => new \ArrayIterator(['b', 'a']), 'method' => 'uasort'];
        // @phpstan-ignore symplify.forbiddenArrayMethodCall (Provider data describes a method call to validate.)
        yield 'iterator keys with case variant' => ['iterator' => new \ArrayIterator(['b' => 1, 'a' => 2]), 'method' => 'UKSORT'];
        // @phpstan-ignore symplify.forbiddenArrayMethodCall (Provider data describes a method call to validate.)
        yield 'recursive iterator' => ['iterator' => new \RecursiveArrayIterator(['b', 'a']), 'method' => 'uasort'];
        // @phpstan-ignore symplify.forbiddenArrayMethodCall (Provider data describes a method call to validate.)
        yield 'array object values' => ['iterator' => new \ArrayObject(['b', 'a']), 'method' => 'uasort'];
        // @phpstan-ignore symplify.forbiddenArrayMethodCall (Provider data describes a method call to validate.)
        yield 'array object keys' => ['iterator' => new \ArrayObject(['b' => 1, 'a' => 2]), 'method' => 'uksort'];
    }

    public function testIteratorSortingRejectsArrayCallbacks(): void
    {
        $twig = new TwigEnvironment(new ArrayLoader([
            'test' => '{% do attribute(values, \'uasort\', [callback]) %}',
        ]));
        $twig->addExtension(new SecurityExtension([]));

        try {
            $twig->render('test', ['values' => new \ArrayIterator(['b', 'a']), 'callback' => [self::class, 'compareIteratorValues']]);
            static::fail('The restricted sorting method must not run');
        } catch (RuntimeError $exception) {
            $previous = $exception->getPrevious();
            static::assertInstanceOf(AdapterException::class, $previous);
            static::assertSame(AdapterException::TWIG_METHOD_CALL_NOT_ALLOWED, $previous->getErrorCode());
        }
    }

    public static function compareIteratorValues(string $left, string $right): int
    {
        return strcmp($left, $right);
    }

    public function testIteratorSortingRestrictionAppliesToRenamedComparatorParameters(): void
    {
        $iterator = new
        /**
         * @extends \ArrayIterator<int, string>
         */
        class(['b', 'a']) extends \ArrayIterator {
            public function uasort(callable $comparator): true
            {
                parent::uasort($comparator);

                return true;
            }
        };
        $twig = new TwigEnvironment(new ArrayLoader([
            'test' => '{% do object.uasort(comparator: "strcmp") %}{{ object|join }}',
        ]));
        $twig->addExtension(new SecurityExtension(['strcmp']));

        $this->expectExceptionObject(new RuntimeError(AdapterException::twigMethodCallNotAllowed($iterator::class, 'uasort')->getMessage()));

        $twig->render('test', ['object' => $iterator]);
    }

    #[DataProvider('stringReplacementCalls')]
    public function testStringReplacementIsDeniedEvenForAllowedCallbacks(object $string, string $template): void
    {
        $twig = new TwigEnvironment(new ArrayLoader(['test' => $template]));
        $twig->addExtension(new SecurityExtension([self::class . '::replaceMatchedText']));

        try {
            $twig->render('test', ['value' => $string, 'callback' => [self::class, 'replaceMatchedText']]);
            static::fail('The restricted replacement method must not run');
        } catch (RuntimeError $exception) {
            $previous = $exception->getPrevious();
            static::assertInstanceOf(AdapterException::class, $previous);
            static::assertSame(AdapterException::TWIG_METHOD_CALL_NOT_ALLOWED, $previous->getErrorCode());
        }
    }

    /**
     * @return \Generator<string, array{object, string}>
     */
    public static function stringReplacementCalls(): \Generator
    {
        yield 'unicode positional replacement' => [new UnicodeString('abc'), '{{ value.replaceMatches("/b/", callback) }}'];
        yield 'byte named replacement' => [new ByteString('abc'), '{{ value.REPLACEMATCHES(fromRegexp: "/b/", to: callback) }}'];
        yield 'attribute replacement' => [new UnicodeString('abc'), '{{ attribute(value, "replaceMatches", ["/b/", callback]) }}'];
    }

    /**
     * @param list<string> $matches
     */
    public static function replaceMatchedText(array $matches): string
    {
        return strtoupper($matches[0]);
    }

    /**
     * @return \Generator<string, array{object: Struct, attribute: string, expected: string|bool|null, arguments?: array}>
     */
    public static function getAttributeDataProvider(): \Generator
    {
        $object = new StructForTests();
        $object->setNoGetter(99);
        $object->setValue('valueValue');
        $object->setVisible(true);

        yield 'null value' => [
            'object' => new ArrayStruct(['test' => null]),
            'attribute' => 'test',
            'expected' => null,
        ];

        yield 'boolean true' => [
            'object' => new ArrayStruct(['test' => true]),
            'attribute' => 'test',
            'expected' => true,
        ];

        yield 'boolean false' => [
            'object' => new ArrayStruct(['test' => false]),
            'attribute' => 'test',
            'expected' => false,
        ];

        yield 'just property' => [
            'object' => new ArrayStruct(['test' => 'value']),
            'attribute' => 'test',
            'expected' => 'value',
        ];

        yield 'getter method' => [
            'object' => $object,
            'attribute' => 'value',
            'expected' => 'valueValue',
        ];

        yield 'isVisible method' => [
            'object' => $object,
            'attribute' => 'isVisible',
            'expected' => true,
        ];

        yield 'method with arguments' => [
            'object' => $object,
            'attribute' => 'getNonExistentProperty',
            'arguments' => ['arg1', 'arg2'],
            'expected' => 'result',
        ];

        yield 'hasser method' => [
            'object' => $object,
            'attribute' => 'children',
            'expected' => true,
        ];

        yield 'isser method takes precedence over hasser method' => [
            'object' => $object,
            'attribute' => 'variants',
            'expected' => false,
        ];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('getAttributeDataProvider')]
    public function testGetAttributeWithVariousInputs(Struct $object, string $attribute, string|bool|null $expected, array $arguments = []): void
    {
        $result = SwTwigFunction::getAttribute(
            $this->environment,
            new Source('', 'empty'),
            $object,
            $attribute,
            $arguments
        );

        static::assertSame($expected, $result);
    }

    public function testGetAttributeFallsBackToCoreExtensionWhenMethodThrows(): void
    {
        $source = new Source('', 'test_template');

        $this->expectExceptionObject(new \RuntimeException('Test exception'));

        $struct = new StructForTests();
        $struct->setThrowException(true);

        SwTwigFunction::getAttribute(
            $this->environment,
            $source,
            $struct,
            'nonExistentProperty'
        );
    }

    /**
     * @return \Generator<string, array{object: object, item: string, arguments: list<mixed>, type: string, method: string}>
     */
    public static function deniedContextCallProvider(): \Generator
    {
        yield 'setter on the context' => [
            'object' => Context::createDefaultContext(),
            'item' => 'setRuleIds',
            'arguments' => [['rule-id']],
            'type' => Template::METHOD_CALL,
            'method' => 'setRuleIds',
        ];

        yield 'scope switch with a callback' => [
            'object' => Context::createDefaultContext(),
            'item' => 'scope',
            'arguments' => [Context::USER_SCOPE, static fn (): null => null],
            'type' => Template::METHOD_CALL,
            'method' => 'scope',
        ];

        yield 'assign inherited from Struct' => [
            'object' => Context::createDefaultContext(),
            'item' => 'assign',
            'arguments' => [['scope' => Context::USER_SCOPE]],
            'type' => Template::METHOD_CALL,
            'method' => 'assign',
        ];

        yield 'setter on a source, which is no Struct' => [
            'object' => new AdminApiSource(null),
            'item' => 'setIsAdmin',
            'arguments' => [true],
            'type' => Template::METHOD_CALL,
            'method' => 'setIsAdmin',
        ];

        yield 'callback with extra permissions on the sales channel context' => [
            'object' => Generator::generateSalesChannelContext(),
            'item' => 'withPermissions',
            'arguments' => [['permission' => true], static fn (): null => null],
            'type' => Template::METHOD_CALL,
            'method' => 'withPermissions',
        ];

        yield 'state flag on the sales channel context' => [
            'object' => Generator::generateSalesChannelContext(),
            'item' => 'addState',
            'arguments' => ['state'],
            'type' => Template::METHOD_CALL,
            'method' => 'addState',
        ];

        yield 'rule lock on the context' => [
            'object' => Context::createDefaultContext(),
            'item' => 'lockRules',
            'arguments' => [],
            'type' => Template::METHOD_CALL,
            'method' => 'lockRules',
        ];

        yield 'extension removed from the context' => [
            'object' => Context::createDefaultContext(),
            'item' => 'removeExtension',
            'arguments' => ['myExtension'],
            'type' => Template::METHOD_CALL,
            'method' => 'removeExtension',
        ];

        yield 'extensions replaced on the sales channel context' => [
            'object' => Generator::generateSalesChannelContext(),
            'item' => 'setExtensions',
            'arguments' => [[]],
            'type' => Template::METHOD_CALL,
            'method' => 'setExtensions',
        ];

        yield 'process-wide trust configuration on the request' => [
            'object' => new Request(),
            'item' => 'setTrustedProxies',
            'arguments' => [['0.0.0.0/0'], Request::HEADER_X_FORWARDED_FOR],
            'type' => Template::METHOD_CALL,
            'method' => 'setTrustedProxies',
        ];

        yield 'request rebuilt from the globals' => [
            'object' => new Request(),
            'item' => 'createFromGlobals',
            'arguments' => [],
            'type' => Template::METHOD_CALL,
            'method' => 'createFromGlobals',
        ];

        yield 'request copy without parentheses' => [
            'object' => new Request(),
            'item' => 'duplicate',
            'arguments' => [],
            'type' => Template::ANY_CALL,
            'method' => 'duplicate',
        ];

        yield 'setter called through attribute() on a Struct' => [
            'object' => Context::createDefaultContext(),
            'item' => 'setRuleIds',
            'arguments' => [['rule-id']],
            'type' => Template::ANY_CALL,
            'method' => 'setRuleIds',
        ];

        yield 'setter called through attribute() on a source' => [
            'object' => new AdminApiSource(null),
            'item' => 'setPermissions',
            'arguments' => [['tax:create']],
            'type' => Template::ANY_CALL,
            'method' => 'setPermissions',
        ];

        yield 'method name in a different case resolves to the declared method' => [
            'object' => Context::createDefaultContext(),
            'item' => 'SETRULEIDS',
            'arguments' => [['rule-id']],
            'type' => Template::METHOD_CALL,
            'method' => 'setRuleIds',
        ];
    }

    /**
     * @param list<mixed> $arguments
     */
    #[DataProvider('deniedContextCallProvider')]
    public function testTemplatesCannotChangeARequestContext(object $object, string $item, array $arguments, string $type, string $method): void
    {
        $this->expectExceptionObject(AdapterException::twigMethodCallNotAllowed($object::class, $method));

        SwTwigFunction::getAttribute($this->environment, new Source('', 'empty'), $object, $item, $arguments, $type);
    }

    public function testDeniedCallLeavesTheContextUnchanged(): void
    {
        $context = Context::createDefaultContext();

        try {
            SwTwigFunction::getAttribute($this->environment, new Source('', 'empty'), $context, 'setRuleIds', [['rule-id']], Template::ANY_CALL);
        } catch (AdapterException) {
        }

        static::assertSame([], $context->getRuleIds());
    }

    /**
     * @return \Generator<string, array{object: object, item: string, type: string, expected: mixed}>
     */
    public static function allowedContextReadProvider(): \Generator
    {
        yield 'getter call on the context' => [
            'object' => Context::createDefaultContext(),
            'item' => 'getScope',
            'type' => Template::METHOD_CALL,
            'expected' => Context::SYSTEM_SCOPE,
        ];

        yield 'property read prefers the getter over the scope() method' => [
            'object' => Context::createDefaultContext(),
            'item' => 'scope',
            'type' => Template::ANY_CALL,
            'expected' => Context::SYSTEM_SCOPE,
        ];

        yield 'read method without a get prefix' => [
            'object' => Context::createDefaultContext(),
            'item' => 'considerInheritance',
            'type' => Template::METHOD_CALL,
            'expected' => false,
        ];

        yield 'isser on a source, which is no Struct' => [
            'object' => new AdminApiSource(null),
            'item' => 'admin',
            'type' => Template::ANY_CALL,
            'expected' => false,
        ];

        yield 'getter on the request' => [
            'object' => new Request(),
            'item' => 'method',
            'type' => Template::ANY_CALL,
            'expected' => Request::METHOD_GET,
        ];

        yield 'read method of the request without a get prefix' => [
            'object' => new Request(),
            'item' => 'preferSafeContent',
            'type' => Template::METHOD_CALL,
            'expected' => false,
        ];
    }

    #[DataProvider('allowedContextReadProvider')]
    public function testTemplatesCanReadARequestContext(object $object, string $item, string $type, mixed $expected): void
    {
        static::assertSame($expected, SwTwigFunction::getAttribute($this->environment, new Source('', 'empty'), $object, $item, type: $type));
    }

    public function testMethodOutsideTheDenyListIsCalled(): void
    {
        $context = Context::createDefaultContext();

        $result = SwTwigFunction::getAttribute($this->environment, new Source('', 'empty'), $context, 'createWithVersionId', ['version-id'], Template::METHOD_CALL);

        static::assertInstanceOf(Context::class, $result);
        static::assertSame('version-id', $result->getVersionId());
    }

    /**
     * @return \Generator<string, array{object: Struct, item: string, arguments: list<mixed>}>
     */
    public static function allowedContextExtensionProvider(): \Generator
    {
        yield 'array extension on the context' => [
            'object' => Context::createDefaultContext(),
            'item' => 'addArrayExtension',
            'arguments' => ['myExtension', ['key' => 'value']],
        ];

        yield 'struct extension on the sales channel context' => [
            'object' => Generator::generateSalesChannelContext(),
            'item' => 'addExtension',
            'arguments' => ['myExtension', new ArrayStruct(['key' => 'value'])],
        ];

        yield 'several extensions on the context without parentheses' => [
            'object' => Context::createDefaultContext(),
            'item' => 'addExtensions',
            'arguments' => [['myExtension' => new ArrayStruct(['key' => 'value'])]],
        ];
    }

    /**
     * @param list<mixed> $arguments
     */
    #[DataProvider('allowedContextExtensionProvider')]
    public function testTemplatesCanExtendARequestContext(Struct $object, string $item, array $arguments): void
    {
        SwTwigFunction::getAttribute($this->environment, new Source('', 'empty'), $object, $item, $arguments, Template::ANY_CALL);

        static::assertTrue($object->hasExtension('myExtension'));
    }

    public function testTemplatesCanStillExtendOtherStructs(): void
    {
        $page = new ArrayStruct();

        SwTwigFunction::getAttribute($this->environment, new Source('', 'empty'), $page, 'addArrayExtension', ['myExtension', ['key' => 'value']], Template::METHOD_CALL);

        static::assertTrue($page->hasExtension('myExtension'));
    }

    public function testCallMacroReturnsNativeResultWithoutExplicitReturn(): void
    {
        static::assertSame('native result', SwTwigFunction::callMacro(static fn (): string => 'native result'));
    }

    public function testCallMacroReturnsExplicitNull(): void
    {
        $result = SwTwigFunction::callMacro(static function (): string {
            SwTwigFunction::returnFromMacro(null);

            return 'native result';
        });

        static::assertNull($result);
    }

    public function testCallMacroKeepsNestedReturnValuesSeparate(): void
    {
        $result = SwTwigFunction::callMacro(static function (): string {
            $nestedResult = SwTwigFunction::callMacro(static function (): string {
                SwTwigFunction::returnFromMacro(['nested result']);

                return 'nested native result';
            });

            SwTwigFunction::returnFromMacro($nestedResult);

            return 'native result';
        });

        static::assertSame(['nested result'], $result);
    }

    public function testCallMacroClearsReturnStateAfterException(): void
    {
        try {
            SwTwigFunction::callMacro(static function (): never {
                SwTwigFunction::returnFromMacro('stale result');

                throw new \RuntimeException('Macro failed');
            });
            static::fail('Expected macro exception');
        } catch (\RuntimeException $exception) {
            static::assertSame('Macro failed', $exception->getMessage());
        }

        static::assertSame('native result', SwTwigFunction::callMacro(static fn (): string => 'native result'));
    }

    public function testReturnOutsideMacroDoesNotLeakIntoNextCall(): void
    {
        SwTwigFunction::returnFromMacro('stale result');

        static::assertSame('native result', SwTwigFunction::callMacro(static fn (): string => 'native result'));
    }
}

/**
 * @internal
 */
class StructForTests extends Struct
{
    private bool $visible;

    private string $value;

    private int $noGetter;

    private bool $throwException = false;

    public function isVisible(): bool
    {
        return $this->visible;
    }

    public function setVisible(bool $visible): void
    {
        $this->visible = $visible;
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function setValue(string $value): void
    {
        $this->value = $value;
    }

    public function setNoGetter(int $noGetter): void
    {
        $this->noGetter = $noGetter;
        if ($this->noGetter > 0) {
            $this->visible = true;
        }
    }

    public function setThrowException(bool $throwException): void
    {
        $this->throwException = $throwException;
    }

    public function getNonExistentProperty(): string
    {
        if ($this->throwException) {
            throw new \RuntimeException('Test exception');
        }

        return 'result';
    }

    public function hasChildren(): bool
    {
        return true;
    }

    public function isVariants(): bool
    {
        return false;
    }

    public function hasVariants(): bool
    {
        return true;
    }
}

/**
 * @internal
 */
class TwigLifecycleMethods
{
    public int $calls = 0;

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        ++$this->calls;
    }

    /**
     * @return array<mixed>
     */
    public function __serialize(): array
    {
        ++$this->calls;

        return [];
    }

    /**
     * @param array<mixed> $arguments
     */
    public function __call(string $name, array $arguments): void
    {
        ++$this->calls;
    }

    public function __get(string $name): string
    {
        ++$this->calls;

        return 'value';
    }

    public function __toString(): string
    {
        return 'value';
    }

    public function __invoke(): void
    {
        ++$this->calls;
    }

    public function __wakeup(): void
    {
        ++$this->calls;
    }

    public function __clone(): void
    {
        ++$this->calls;
    }

    public function unserialize(string $data): void
    {
        ++$this->calls;
    }
}
