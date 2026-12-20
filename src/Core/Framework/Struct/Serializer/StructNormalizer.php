<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Struct\Serializer;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Struct;
use Symfony\Component\Serializer\Encoder\JsonDecode;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Exception\InvalidArgumentException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

#[Package('framework')]
class StructNormalizer implements DenormalizerInterface, NormalizerInterface
{
    private const MAX_DEPTH = 64;

    /**
     * Internal cache property which contains created reflection classes
     *
     * @var array<class-string<object>, \ReflectionClass<object>>
     */
    private array $classes = [];

    /**
     * {@inheritdoc}
     *
     * @return array<string, mixed>|\ArrayObject<string, mixed>|bool|float|int|string|null
     */
    public function normalize(mixed $object, ?string $format = null, array $context = []): float|array|\ArrayObject|bool|int|string|null
    {
        $encoder = new JsonEncode();

        return (new JsonDecode([JsonDecode::ASSOCIATIVE => true]))->decode($encoder->encode($object, 'json'), 'json');
    }

    /**
     * {@inheritdoc}
     *
     * @param array<string, mixed> $context
     */
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof Struct;
    }

    /**
     * {@inheritdoc}
     *
     * @param array<string, mixed> $context
     */
    public function denormalize(mixed $data, ?string $type = null, ?string $format = null, array $context = []): mixed
    {
        return $this->denormalizeValue($data, $type, 0);
    }

    /**
     * {@inheritdoc}
     *
     * @param array<string, mixed> $context
     */
    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        if (!\is_array($data) || !\array_key_exists('_class', $data) || !\is_string($data['_class'])) {
            return false;
        }

        $class = $data['_class'];
        if ($type === 'array' || $type === Struct::class) {
            if (!is_subclass_of($class, Struct::class)) {
                return false;
            }
        } elseif (!is_a($type, Struct::class, true) || !is_a($class, $type, true)) {
            return false;
        }

        return !$this->getReflectionClass($class)->isAbstract();
    }

    /**
     * @return array<string, bool>
     */
    public function getSupportedTypes(?string $format): array
    {
        return [
            Struct::class => false,
            'array' => false,
        ];
    }

    private function denormalizeValue(mixed $data, ?string $type, int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            // @phpstan-ignore shopware.domainException (Symfony's DenormalizerInterface declares this exception for unsupported input.)
            throw new InvalidArgumentException('Maximum denormalization depth exceeded.');
        }

        if (\is_string($data) && $date = $this->createDate($data)) {
            return $date;
        }

        if (!\is_array($data)) {
            return $data;
        }

        if (!$this->isObject($data)) {
            return array_map(fn (mixed $item): mixed => $this->denormalizeValue($item, null, $depth + 1), $data);
        }

        $class = $data['_class'];
        if (!\is_string($class)) {
            // @phpstan-ignore shopware.domainException (Symfony's DenormalizerInterface declares this exception for unsupported input.)
            throw new InvalidArgumentException('The "_class" property must be a string.');
        }
        unset($data['_class']);

        /** @var class-string<object> $class */
        $reflectionClass = $this->resolveStructReflection($class, $type);

        // iterate arguments to resolve other serialized objects
        $arguments = array_map(fn (mixed $argument): mixed => $this->denormalizeValue($argument, null, $depth + 1), $data);

        // create object instance
        return $this->createInstance($reflectionClass, $arguments);
    }

    /**
     * @param array<string, mixed> $argument
     */
    private function isObject(array $argument): bool
    {
        return \array_key_exists('_class', $argument);
    }

    /**
     * @param class-string<object> $class
     *
     * @return \ReflectionClass<Struct>
     */
    private function resolveStructReflection(string $class, ?string $type): \ReflectionClass
    {
        try {
            $reflectionClass = $this->getReflectionClass($class);
        } catch (\ReflectionException $exception) {
            // @phpstan-ignore shopware.domainException (Symfony's DenormalizerInterface declares this exception for unsupported input.)
            throw new InvalidArgumentException($exception->getMessage());
        }

        if (!$reflectionClass->isSubclassOf(Struct::class)) {
            // @phpstan-ignore shopware.domainException (Symfony's DenormalizerInterface declares this exception for unsupported input.)
            throw new InvalidArgumentException(\sprintf('Unable to unserialize a non-struct class: %s', $reflectionClass->getName()));
        }

        if ($reflectionClass->isAbstract()) {
            // @phpstan-ignore shopware.domainException (Symfony's DenormalizerInterface declares this exception for unsupported input.)
            throw new InvalidArgumentException(\sprintf('Unable to unserialize an abstract class: %s', $reflectionClass->getName()));
        }

        if ($type !== null && $type !== 'array' && !is_a($reflectionClass->getName(), $type, true)) {
            // @phpstan-ignore shopware.domainException (Symfony's DenormalizerInterface declares this exception for unsupported input.)
            throw new InvalidArgumentException(\sprintf('Unable to unserialize class "%s" into expected type "%s".', $reflectionClass->getName(), $type));
        }

        /** @var \ReflectionClass<Struct> $reflectionClass */
        return $reflectionClass;
    }

    /**
     * @param \ReflectionClass<Struct> $reflectionClass
     * @param array<string, mixed> $arguments
     */
    private function createInstance(\ReflectionClass $reflectionClass, array $arguments): Struct
    {
        $struct = $reflectionClass->newInstanceWithoutConstructor();

        if (!$reflectionClass->getConstructor()) {
            $struct->assign($arguments);

            return $struct;
        }

        $constructorParams = $reflectionClass->getConstructor()->getParameters();
        if (\count($constructorParams) <= 0) {
            $struct->assign($arguments);

            return $struct;
        }
        $params = [];

        foreach ($constructorParams as $constructorParam) {
            $name = $constructorParam->getName();

            if (!\array_key_exists($name, $arguments)) {
                if (!$constructorParam->isOptional()) {
                    // @phpstan-ignore shopware.domainException (Symfony's DenormalizerInterface declares this exception for invalid arguments.)
                    throw new InvalidArgumentException(\sprintf(
                        'Required constructor parameter missing: "$%s". Please check if the property is protected and not private.',
                        $name
                    ));
                }

                $params[] = $constructorParam->getDefaultValue();

                continue;
            }

            $params[] = $arguments[$name];

            unset($arguments[$name]);
        }

        $struct = $reflectionClass->newInstanceArgs($params);
        $struct->assign($arguments);

        return $struct;
    }

    /**
     * @param class-string<object> $class
     *
     * @return \ReflectionClass<object>
     */
    private function getReflectionClass(string $class): \ReflectionClass
    {
        if (!isset($this->classes[$class])) {
            $this->classes[$class] = new \ReflectionClass($class);
        }

        return $this->classes[$class];
    }

    private function createDate(string $date): ?\DateTimeInterface
    {
        $d = \DateTime::createFromFormat(\DateTime::ATOM, $date);

        if ($d && $d->format(\DateTime::ATOM) === $date) {
            return $d;
        }

        return null;
    }
}
