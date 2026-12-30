<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Twig;

use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Api\Context\ContextSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\FieldVisibility;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\String\AbstractString;
use Twig\Environment;
use Twig\Error\RuntimeError;
use Twig\Extension\CoreExtension;
use Twig\Extension\SandboxExtension;
use Twig\Markup;
use Twig\Runtime\EscaperRuntime;
use Twig\Sandbox\SecurityError;
use Twig\Source;
use Twig\Template;

#[Package('framework')]
/**
 * @deprecated tag:v6.7.0 - reason:becomes-internal - Will be internal
 */
class SwTwigFunction
{
    private const METHOD_RESTRICTIONS = [
        Context::class => [
            'pattern' => '/^(set|add|remove|lock)[A-Z]/',
            'methods' => ['scope', 'state', 'live', 'withPermissions', 'enableInheritance', 'disableInheritance', 'assign', 'assignRecursive'],
            'allow' => ['addExtension', 'addArrayExtension', 'addExtensions'],
        ],
        SalesChannelContext::class => [
            'pattern' => '/^(set|add|remove|lock)[A-Z]/',
            'methods' => ['scope', 'state', 'live', 'withPermissions', 'enableInheritance', 'disableInheritance', 'assign', 'assignRecursive'],
            'allow' => ['addExtension', 'addArrayExtension', 'addExtensions'],
        ],
        ContextSource::class => [
            'pattern' => '/^(set|add|remove|lock)[A-Z]/',
            'methods' => ['scope', 'state', 'live', 'withPermissions', 'enableInheritance', 'disableInheritance', 'assign', 'assignRecursive'],
            'allow' => ['addExtension', 'addArrayExtension', 'addExtensions'],
        ],
        Request::class => [
            'pattern' => '/^set[A-Z]/',
            'methods' => ['initialize', 'createFromGlobals', 'create', 'duplicate', 'overrideGlobals', 'enableHttpMethodParameterOverride'],
        ],
        \Closure::class => [
            'methods' => ['fromCallable', 'bind', 'bindTo', 'call'],
        ],
        \ArrayIterator::class => ['methods' => ['uasort', 'uksort']],
        \ArrayObject::class => ['methods' => ['uasort', 'uksort']],
        AbstractString::class => ['methods' => ['replaceMatches']],
    ];

    /**
     * @deprecated tag:v6.7.0 - Will be removed
     */
    public static mixed $macroResult = null;

    /**
     * Denied methods by class, keyed by lower-case name as PHP resolves them.
     *
     * @var array<class-string, array<string, string>>
     */
    private static array $deniedMethodsByClass = [];

    /**
     * @var array<int, array{returned: bool, value: mixed}>
     */
    private static array $macroReturnStack = [];

    public static function returnFromMacro(mixed $value): void
    {
        $stackIndex = array_key_last(self::$macroReturnStack);
        if ($stackIndex === null) {
            return;
        }

        self::$macroReturnStack[$stackIndex] = ['returned' => true, 'value' => $value];
    }

    /**
     * Returns the attribute value for a given array/object.
     *
     * @param mixed $object The object or array from where to get the item
     * @param mixed $item The item to get from the array or object
     * @param array<int|mixed> $arguments An array of arguments to pass if the item is an object method
     * @param string $type The type of attribute (@see \Twig\Template constants)
     * @param bool $isDefinedTest Whether this is only a defined check
     * @param bool $ignoreStrictCheck Whether to ignore the strict attribute check or not
     * @param int $lineno The template line where the attribute was called
     *
     * @throws RuntimeError if the attribute does not exist and Twig is running in strict mode and $isDefinedTest is false
     *
     * @return mixed The attribute value, or a Boolean when $isDefinedTest is true, or null when the attribute is not set and $ignoreStrictCheck is true
     *
     * @internal
     */
    public static function getAttribute(Environment $env, Source $source, mixed $object, mixed $item, array $arguments = [], $type = /* Template::ANY_CALL */ 'any', $isDefinedTest = false, $ignoreStrictCheck = false, bool $sandboxed = false, int $lineno = -1)
    {
        $readingRestrictedData = false;
        try {
            if ($object instanceof Struct) {
                FieldVisibility::$isInTwigRenderingContext = true;
            }

            if ($sandboxed && $item instanceof \Stringable) {
                $env->getExtension(SandboxExtension::class)->ensureToStringAllowed($item, $lineno, $source);
            }

            if (!$sandboxed && $type === Template::ARRAY_CALL
                && (str_starts_with((string) $item, '__') || strtolower((string) $item) === 'unserialize'
                    || $object instanceof \ArrayIterator || $object instanceof \ArrayObject)
            ) {
                return CoreExtension::getAttribute($env, $source, $object, $item, $arguments, $type, $isDefinedTest, $ignoreStrictCheck, $sandboxed, $lineno);
            }

            if (\is_object($object) && $type !== Template::METHOD_CALL
                && (str_starts_with((string) $item, '__') || isset((self::$deniedMethodsByClass[$object::class] ??= self::deniedMethods($object))[strtolower((string) $item)]))
                && (!$object instanceof Struct || (!method_exists($object, (string) $item) && !method_exists($object, 'get' . $item) && !method_exists($object, 'is' . $item)))
            ) {
                // Finish an authorized data read here, without probing an offset twice or falling back to a method.
                if ($object instanceof \ArrayAccess) {
                    $arrayItem = \is_bool($item) || \is_float($item) ? (int) $item : $item;
                    if ($arrayItem instanceof \Stringable && ($object instanceof \ArrayObject || $object instanceof \ArrayIterator)) {
                        $arrayItem = (string) $arrayItem;
                    }
                    if ($sandboxed && !\in_array($object::class, CoreExtension::ARRAY_LIKE_CLASSES, true)) {
                        $env->getExtension(SandboxExtension::class)->checkPropertyAllowed($object, $arrayItem, $lineno, $source);
                    }
                    $readingRestrictedData = true;
                    if ($object->offsetExists($arrayItem)) {
                        return $isDefinedTest ? true : $object->offsetGet($arrayItem);
                    }
                    $readingRestrictedData = false;
                }
                if (\array_key_exists((string) $item, get_object_vars($object))) {
                    if ($sandboxed) {
                        $env->getExtension(SandboxExtension::class)->checkPropertyAllowed($object, (string) $item, $lineno, $source);
                    }

                    // @phpstan-ignore-next-line
                    return $isDefinedTest ? true : $object->$item;
                }
            }

            // Native and dynamically dispatched magic methods may not be enumerated by get_class_methods().
            if (\is_object($object) && str_starts_with((string) $item, '__')) {
                if ($type !== Template::METHOD_CALL && $arguments === [] && !method_exists($object, (string) $item) && !method_exists($object, '__call')
                    && (!$object instanceof Struct || (!method_exists($object, 'get' . $item) && !method_exists($object, 'is' . $item)))
                ) {
                    return CoreExtension::getAttribute($env, $source, $object, $item, $arguments, $type, $isDefinedTest, $ignoreStrictCheck, $sandboxed, $lineno);
                }
                self::$deniedMethodsByClass[$object::class] ??= self::deniedMethods($object);
                self::assertCallAllowed($object, (string) $item, $type);
                $readingRestrictedData = true;
            }

            if ($object instanceof Struct) {
                if ($type === Template::METHOD_CALL) {
                    if (isset((self::$deniedMethodsByClass[$object::class] ??= self::deniedMethods($object))[strtolower((string) $item)])) {
                        self::assertCallAllowed($object, (string) $item, $type);
                    }

                    // @phpstan-ignore-next-line
                    return $object->$item(...$arguments);
                }

                $getter = 'get' . (string) $item;
                $isGetter = 'is' . (string) $item;

                if (method_exists($object, $getter)) { // @phpstan-ignore-next-line
                    return $object->$getter();
                }

                if (method_exists($object, $isGetter)) { // @phpstan-ignore-next-line
                    return $object->$isGetter();
                }

                if (method_exists($object, $item)) {
                    if (isset((self::$deniedMethodsByClass[$object::class] ??= self::deniedMethods($object))[strtolower((string) $item)])) {
                        self::assertCallAllowed($object, (string) $item, $type);
                    }

                    // @phpstan-ignore-next-line
                    return $object->$item();    // property()
                }
            } elseif (\is_object($object) && isset((self::$deniedMethodsByClass[$object::class] ??= self::deniedMethods($object))[strtolower((string) $item)])) {
                self::assertCallAllowed($object, (string) $item, $type);
            }

            return CoreExtension::getAttribute($env, $source, $object, $item, $arguments, $type, $isDefinedTest, $ignoreStrictCheck, $sandboxed, $lineno);
        } catch (AdapterException|SecurityError $exception) {
            // This also covers a security rejection propagated by a nested method call.
            throw $exception;
        } catch (\Throwable $exception) {
            if ($readingRestrictedData) {
                throw $exception;
            }

            return CoreExtension::getAttribute($env, $source, $object, $item, $arguments, $type, $isDefinedTest, $ignoreStrictCheck, $sandboxed, $lineno);
        } finally {
            FieldVisibility::$isInTwigRenderingContext = false;
        }
    }

    /**
     * Escapes a string.
     *
     * @param mixed $string The value to be escaped
     * @param string $strategy The escaping strategy
     * @param ?string $charset The charset
     * @param bool $autoescape Whether the function is called by the auto-escaping feature (true) or by the developer (false)
     *
     * @return string|Markup
     */
    public static function escapeFilter(Environment $env, mixed $string, string $strategy = 'html', $charset = null, $autoescape = false)
    {
        if ($string === null) {
            $string = '';
        }

        if (\is_int($string)) {
            $string = (string) $string;
        }
        static $strings = [];

        $isString = \is_string($string);

        if ($isString && isset($strings[$string][$strategy])) {
            return $strings[$string][$strategy];
        }

        $result = $env->getRuntime(EscaperRuntime::class)->escape($string, $strategy, $charset, $autoescape);

        if (!$isString) {
            return $result;
        }

        $strings[$string][$strategy] = $result;

        return $result;
    }

    /**
     * @param \Closure(): mixed $macro
     */
    public static function callMacro(\Closure $macro): mixed
    {
        $stackIndex = \count(self::$macroReturnStack);
        self::$macroReturnStack[$stackIndex] = ['returned' => false, 'value' => null];

        try {
            $result = $macro();
            $return = self::$macroReturnStack[$stackIndex];
        } finally {
            unset(self::$macroReturnStack[$stackIndex]);
        }

        return $return['returned'] ? $return['value'] : $result;
    }

    private static function assertCallAllowed(object $object, string $item, string $type): void
    {
        $method = self::$deniedMethodsByClass[$object::class][strtolower($item)]
            ?? (str_starts_with($item, '__') ? strtolower($item) : null);
        if ($method === null) {
            return;
        }

        if ($type !== Template::METHOD_CALL) {
            // Structs prefer get/is accessors; other objects may expose properties or array keys.
            if ($object instanceof Struct) {
                if (method_exists($object, 'get' . $item) || method_exists($object, 'is' . $item)) {
                    return;
                }
            } elseif (\array_key_exists($item, get_object_vars($object))) {
                return;
            }
        }

        throw AdapterException::twigMethodCallNotAllowed($object::class, $method);
    }

    /**
     * @return array<string, string>
     */
    private static function deniedMethods(object $object): array
    {
        $deniedMethods = ['__construct' => '__construct', 'unserialize' => 'unserialize'];
        $methods = get_class_methods($object);
        foreach ($methods as $method) {
            if (str_starts_with($method, '__')) {
                $deniedMethods[strtolower($method)] = $method;
            }
        }

        foreach (self::METHOD_RESTRICTIONS as $class => $restriction) {
            if (!$object instanceof $class) {
                continue;
            }

            if (!isset($restriction['pattern'])) {
                foreach ($restriction['methods'] as $method) {
                    $deniedMethods[strtolower($method)] = $method;
                }

                continue;
            }

            foreach ($methods as $method) {
                if (\in_array($method, $restriction['allow'] ?? [], true)) {
                    continue;
                }

                if (preg_match($restriction['pattern'], $method) === 1 || \in_array($method, $restriction['methods'], true)) {
                    $deniedMethods[strtolower($method)] = $method;
                }
            }
        }

        return $deniedMethods;
    }
}
