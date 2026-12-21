<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Adapter\Twig;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Twig\SwTwigFunction;
use Shopware\Core\Framework\Adapter\Twig\TwigEnvironment;
use Shopware\Core\Framework\DataAbstractionLayer\FieldVisibility;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayEntity;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Struct\Struct;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\SecurityNotAllowedMethodError;
use Twig\Sandbox\SecurityNotAllowedPropertyError;
use Twig\Sandbox\SecurityPolicy;
use Twig\Source;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(SwTwigFunction::class)]
class RestrictedAttributeTest extends TestCase
{
    public function testMetadataRemainsReadable(): void
    {
        $twig = new TwigEnvironment(new ArrayLoader([
            'test' => '{{ data.__typename }}|{{ object.__typename is defined ? "yes" : "no" }}|{{ struct.__typename }}',
        ]));

        static::assertSame('Product|no|Struct', $twig->render('test', [
            'data' => new ArrayStruct(['__typename' => 'Product']),
            'object' => new \stdClass(),
            'struct' => new class extends Struct {
                public string $__typename = 'Struct';
            },
        ]));
    }

    #[DataProvider('sandboxPermissions')]
    public function testSandboxChecksPermissionsBeforeProbingAnOffset(bool $allowed): void
    {
        $twig = new TwigEnvironment(new ArrayLoader());
        $object = new RestrictedAttributeArray(['__serialize' => 'data']);
        $twig->addExtension(new SandboxExtension(new SecurityPolicy([], [], [], $allowed ? [$object::class => ['__serialize']] : []), true));

        if (!$allowed) {
            $this->expectException(SecurityNotAllowedPropertyError::class);
        }

        try {
            static::assertSame('data', SwTwigFunction::getAttribute($twig, new Source('', 'test'), $object, '__serialize', sandboxed: true));
        } finally {
            static::assertSame($allowed ? 1 : 0, $object->probes);
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function sandboxPermissions(): iterable
    {
        yield 'allowed' => [true];
        yield 'denied' => [false];
    }

    public function testOffsetFailureDoesNotRetryLookupOrInvokeTheMethod(): void
    {
        $twig = new TwigEnvironment(new ArrayLoader());
        $object = new RestrictedAttributeArray(['__serialize' => 'data']);
        $object->failProbe = true;
        $this->expectExceptionObject(new \RuntimeException('Offset failed'));

        try {
            SwTwigFunction::getAttribute($twig, new Source('', 'test'), $object, '__serialize');
        } finally {
            static::assertSame(1, $object->probes);
        }
    }

    public function testSandboxChecksStringableKeysBeforeConversion(): void
    {
        $twig = new TwigEnvironment(new ArrayLoader());
        $twig->addExtension(new SandboxExtension(new SecurityPolicy(), true));
        $key = new class implements \Stringable {
            public int $calls = 0;

            public function __toString(): string
            {
                ++$this->calls;

                return '__serialize';
            }
        };
        $this->expectException(SecurityNotAllowedMethodError::class);

        try {
            SwTwigFunction::getAttribute($twig, new Source('', 'test'), new \ArrayObject(), $key, sandboxed: true);
        } finally {
            static::assertSame(0, $key->calls);
        }
    }

    public function testEarlyReadsRespectInternalFieldVisibility(): void
    {
        $twig = new TwigEnvironment(new ArrayLoader([
            'test' => '{{ data.__typename is defined ? "visible" : "hidden" }}|{{ data["__typename"] is defined ? "visible" : "hidden" }}',
        ]));
        $data = new ArrayEntity(['__typename' => 'internal']);
        $data->internalSetEntityData('test', new FieldVisibility(['__typename']));

        static::assertSame('hidden|hidden', $twig->render('test', ['data' => $data]));
        static::assertFalse(FieldVisibility::$isInTwigRenderingContext);
    }

    public function testFailingAlternateGetterDoesNotFallBackToTheRestrictedMethod(): void
    {
        $twig = new TwigEnvironment(new ArrayLoader());
        $object = new class extends Struct {
            public int $calls = 0;

            public \RuntimeException $failure;

            public function get__clone(): never
            {
                ++$this->calls;

                throw $this->failure;
            }
        };
        $object->failure = new \RuntimeException('Getter failed');
        $this->expectExceptionObject($object->failure);

        try {
            SwTwigFunction::getAttribute($twig, new Source('', 'test'), $object, '__clone');
        } finally {
            static::assertSame(1, $object->calls);
        }
    }
}

/**
 * @internal
 *
 * @extends \ArrayObject<string, string>
 */
class RestrictedAttributeArray extends \ArrayObject
{
    public int $probes = 0;

    public bool $failProbe = false;

    public function offsetExists(mixed $key): bool
    {
        ++$this->probes;
        if ($this->failProbe) {
            throw new \RuntimeException('Offset failed');
        }

        // A second probe must never allow lookup to fall back to __serialize().
        return $this->probes === 1 && parent::offsetExists($key);
    }
}
