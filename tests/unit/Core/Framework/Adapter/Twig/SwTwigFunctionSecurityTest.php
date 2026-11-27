<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Adapter\Twig\SecurityExtension;
use Shopware\Core\Framework\Adapter\Twig\SwTwigFunction;
use Shopware\Core\Framework\Adapter\Twig\TwigEnvironment;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Struct\Collection;
use Shopware\Core\Framework\Struct\Struct;
use Symfony\Component\String\ByteString;
use Symfony\Component\String\UnicodeString;
use Twig\Error\RuntimeError;
use Twig\Loader\ArrayLoader;
use Twig\Source;
use Twig\Template;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SwTwigFunction::class)]
class SwTwigFunctionSecurityTest extends TestCase
{
    #[DataProvider('restrictedMethods')]
    public function testRestrictedMethodsCannotRun(string $template, object $object, string $method): void
    {
        $twig = new TwigEnvironment(new ArrayLoader(['test' => $template]));
        $twig->addExtension(new SecurityExtension(['strcmp', 'strtoupper']));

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
    public static function restrictedMethods(): \Generator
    {
        yield 'struct constructor' => ['{% do object.__construct({}) %}', new ArrayStruct(), '__construct'];
        yield 'ordinary constructor through attribute' => ['{% do attribute(object, "__CONSTRUCT", [[]]) %}', new \ArrayObject(), '__construct'];
        yield 'closure factory' => ['{% do (value => value).fromCallable("strtoupper") %}', new \stdClass(), 'fromCallable'];
        yield 'closure bind' => ['{% do (value => value).bind(value => value, object) %}', new \stdClass(), 'bind'];
        yield 'closure bindTo case variant' => ['{% do (value => value).BINDTO(object) %}', new \stdClass(), 'bindTo'];
        yield 'closure call through attribute' => ['{% do attribute(value => value, "call", [object]) %}', new \stdClass(), 'call'];
        yield 'closure invocation' => ['{{ (value => value).__invoke("value") }}', new \stdClass(), '__invoke'];
        yield 'iterator legacy restoration' => ['{% do object.unserialize("data") %}', new \ArrayIterator(), 'unserialize'];
        yield 'iterator modern restoration' => ['{% do object.__unserialize([]) %}', new \ArrayIterator(), '__unserialize'];
        yield 'array object restoration' => ['{% do object.__UNSERIALIZE([]) %}', new \ArrayObject(), '__unserialize'];
        yield 'inherited restoration' => ['{% do object.__unserialize([]) %}', new \RecursiveArrayIterator(), '__unserialize'];
        yield 'iterator sorting with allowed callback' => ['{% do object.uasort(callback: "strcmp") %}', new \ArrayIterator(['b', 'a']), 'uasort'];
        yield 'array object sorting with arrow' => ['{% do object.uksort((a, b) => a <=> b) %}', new \ArrayObject(['b' => 1, 'a' => 2]), 'uksort'];
        yield 'recursive sorting through attribute' => ['{% do attribute(object, "UASORT", ["strcmp"]) %}', new \RecursiveArrayIterator(['b', 'a']), 'uasort'];
        yield 'literal Unicode replacement' => ['{{ object.replaceMatches("/b/", "B") }}', new UnicodeString('abc'), 'replaceMatches'];
        yield 'byte replacement with arrow' => ['{{ object.replaceMatches(fromRegexp: "/b/", to: matches => matches[0]|upper) }}', new ByteString('abc'), 'replaceMatches'];
        yield 'Unicode restoration' => ['{% do object.__unserialize({"string": "changed"}) %}', new UnicodeString('abc'), '__unserialize'];
        yield 'byte restoration' => ['{% do object.__unserialize({"string": "changed"}) %}', new ByteString('abc'), '__unserialize'];
        yield 'legacy restoration on another class' => ['{% do object.UNSERIALIZE("data") %}', new BackportLifecycleObject(), 'unserialize'];
        yield 'modern restoration on another class' => ['{% do object.__unserialize([]) %}', new BackportLifecycleObject(), '__unserialize'];
        yield 'explicit magic forwarding' => ['{% do object.__call("unserialize", ["data"]) %}', new BackportLifecycleObject(), '__call'];
        yield 'dynamic magic forwarding' => ['{% do object.__notdeclared() %}', new BackportLifecycleObject(), '__notdeclared'];
        yield 'explicit string conversion' => ['{{ object.__toString() }}', new BackportLifecycleObject(), '__toString'];
        yield 'inherited struct clone through property' => ['{% do object.__clone %}', new ArrayStruct(), '__clone'];
        yield 'method call despite matching key' => ['{% do object.__serialize() %}', new \ArrayObject(['__serialize' => 'data']), '__serialize'];
    }

    public function testNestedAdapterExceptionDoesNotRetryTheOuterMethod(): void
    {
        $twig = new TwigEnvironment(new ArrayLoader());
        $object = new class extends Struct {
            public int $calls = 0;

            public function run(): void
            {
                ++$this->calls;

                throw AdapterException::invalidTemplateSyntax('Nested rendering rejected');
            }
        };
        $this->expectExceptionObject(AdapterException::invalidTemplateSyntax('Nested rendering rejected'));

        try {
            SwTwigFunction::getAttribute($twig, new Source('', 'test'), $object, 'run', [], Template::METHOD_CALL);
        } finally {
            static::assertSame(1, $object->calls);
        }
    }

    public function testArrayKeysArrowCallbacksAndImplicitConversionRemainUsable(): void
    {
        $twig = new TwigEnvironment(new ArrayLoader([
            'test' => '{{ data["__construct"] }}|{{ data["__clone"] }}|{{ wrapper.__serialize }}|{{ iterator.__unserialize }}|{{ ["b", "a"]|sort((a, b) => a <=> b)|join }}|{{ collection.map(value => value|upper)|join }}|{{ stringable }}',
        ]));
        $twig->addExtension(new SecurityExtension([]));

        static::assertSame('construct|clone|serialize|unserialize|ab|VALUE|value', $twig->render('test', [
            'data' => new ArrayStruct(['__construct' => 'construct', '__clone' => 'clone']),
            'wrapper' => new \ArrayObject(['__serialize' => 'serialize']),
            'iterator' => new \ArrayIterator(['__unserialize' => 'unserialize']),
            'collection' => new
            /**
             * @extends Collection<string>
             */
            class(['value']) extends Collection {},
            'stringable' => new BackportLifecycleObject(),
        ]));
    }
}

/**
 * @internal
 */
class BackportLifecycleObject
{
    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        TestCase::fail('Deserialization must not run');
    }

    /**
     * @param array<mixed> $arguments
     */
    public function __call(string $name, array $arguments): void
    {
        TestCase::fail('Magic dispatch must not run');
    }

    public function __toString(): string
    {
        return 'value';
    }

    public function unserialize(string $data): void
    {
        TestCase::fail('Deserialization must not run');
    }
}
