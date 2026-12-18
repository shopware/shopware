<?php declare(strict_types=1);

namespace Shopware\Core\Content\Media\Cms;

use Shopware\Core\Content\Cms\DataResolver\CmsConfigPath;
use Shopware\Core\Content\Cms\DataResolver\Element\CmsElementResolverInterface;
use Shopware\Core\Content\Cms\DataResolver\FieldConfig;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Reads the media of a CMS element from its config by paths into the static value of a field, see {@see CmsConfigPath}.
 * Each path has to end at a media id or a list of media ids.
 *
 * @final
 */
#[Package('discovery')]
class CmsElementMediaIdsProvider implements CmsElementMediaIdsProviderInterface
{
    /**
     * @param CmsElementResolverInterface $resolver resolver of the CMS element, the provider supports its type
     * @param list<string> $paths paths to the media ids in the config, like `sliderItems.*.mediaId`
     */
    public function __construct(
        private readonly CmsElementResolverInterface $resolver,
        private readonly array $paths,
    ) {
    }

    public function supports(string $type): bool
    {
        return $type === $this->resolver->getType();
    }

    public function getMediaIds(array $config): array
    {
        $mediaIds = [];
        foreach ($this->paths as $path) {
            array_push($mediaIds, ...$this->getMediaIdsByPath($config, $path));
        }

        return $mediaIds;
    }

    /**
     * @param array<string, array{source?: string, value?: mixed}> $config
     *
     * @return list<string>
     */
    private function getMediaIdsByPath(array $config, string $path): array
    {
        $configPath = new CmsConfigPath($path);
        $field = $config[$configPath->field] ?? null;
        if (!\is_array($field) || ($field['source'] ?? null) !== FieldConfig::SOURCE_STATIC) {
            return [];
        }

        $mediaIds = [];
        foreach ($configPath->read($field['value'] ?? null) as $value) {
            foreach (\is_array($value) && array_is_list($value) ? $value : [$value] as $mediaId) {
                if (\is_string($mediaId) && Uuid::isValid(strtolower($mediaId))) {
                    $mediaIds[] = $mediaId;
                }
            }
        }

        return $mediaIds;
    }
}
