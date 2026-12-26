<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Struct;

use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;

#[Package('framework')]
trait CreateFromTrait
{
    public static function createFrom(Struct $object): static
    {
        // No need to catch ReflectionException, as `static::class` already ensures, that the class exists
        $self = (new \ReflectionClass(static::class))->newInstanceWithoutConstructor();

        $objectVariables = get_object_vars($object);
        if (method_exists($self, 'assign')) {
            $self->assign($objectVariables);

            return $self;
        }

        foreach ($objectVariables as $property => $value) {
            try {
                // @phpstan-ignore property.dynamicName (We have to allow dynamic properties here to copy all variables)
                $self->$property = $value;
            } catch (\TypeError $error) {
                if (Feature::has('v6.9.0.0') && Feature::isActive('v6.9.0.0')) {
                    /** @phpstan-ignore shopware.domainException (If trait is used directly, PHPStan complains about the wrong domain) */
                    throw StructException::assignTypeError($error);
                }

                Feature::triggerDeprecationOrThrow(
                    'v6.9.0.0',
                    'createFrom() will fail in Shopware 6.9: ' . $error->getMessage(),
                    '6.7.18.0',
                    silentUntil: 'v6.8.0.0',
                );
            } catch (\Throwable $e) {
                /** @deprecated tag:v6.9.0 - Remove this catch branch. */
                if (Feature::has('v6.9.0.0') && Feature::isActive('v6.9.0.0')) {
                    throw $e;
                }

                Feature::triggerDeprecationOrThrow(
                    'v6.9.0.0',
                    'createFrom() will fail in Shopware 6.9: ' . $e->getMessage(),
                    '6.7.18.0',
                    silentUntil: 'v6.8.0.0',
                );
            }
        }

        return $self;
    }
}
