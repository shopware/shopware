<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\EntityLoader;

use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\AbstractContentDataLoaderConfig;
use Shopware\Core\Framework\ContentSystem\Hydration\DataLoader\AbstractContentDataLoaderConfigSerializer;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationPathRule;
use Shopware\Core\Framework\Log\Package;

/**
 * @phpstan-import-type EntityLoaderConfigData from EntityLoaderConfig
 *
 * @internal
 *
 * @final
 */
#[Package('framework')]
class EntityLoaderConfigSerializer extends AbstractContentDataLoaderConfigSerializer
{
    public function __construct(
        private readonly RootAssociationPathRule $rootAssociationPathRule,
    ) {
    }

    public static function getSource(): string
    {
        return EntityLoader::SOURCE;
    }

    public function decode(array $data): AbstractContentDataLoaderConfig
    {
        if (!\array_key_exists('entity', $data) || !\is_string($data['entity']) || $data['entity'] === '') {
            throw ContentSystemException::invalidFieldValueType('entity', 'non-empty string', \gettype($data['entity'] ?? null));
        }
        $entity = $data['entity'];

        if (!\array_key_exists('property', $data) || !\is_string($data['property']) || $data['property'] === '') {
            throw ContentSystemException::invalidFieldValueType('property', 'non-empty string', \gettype($data['property'] ?? null));
        }
        $property = $data['property'];

        $associations = [];
        if (\array_key_exists('associations', $data)) {
            $value = $data['associations'];

            if (!\is_array($value) || !array_is_list($value)) {
                throw ContentSystemException::invalidFieldValueType('associations', 'list of association paths', get_debug_type($value));
            }

            foreach ($value as $index => $path) {
                if (!\is_string($path)) {
                    throw ContentSystemException::invalidFieldValueType('associations.' . $index, 'association path', get_debug_type($path));
                }

                if (!$this->rootAssociationPathRule->isValidPath($path)) {
                    throw ContentSystemException::invalidFieldValueType('associations.' . $index, 'association path', \sprintf('\'%s\'', $path));
                }
            }

            $associations = $value;
        }

        return new EntityLoaderConfig($entity, $property, $associations);
    }

    /**
     * @return EntityLoaderConfigData
     */
    public function encode(AbstractContentDataLoaderConfig $config): array
    {
        if (!$config instanceof EntityLoaderConfig) {
            throw ContentSystemException::invalidFieldValueType('config', EntityLoaderConfig::class, $config::class);
        }

        return $config->jsonSerialize();
    }
}
