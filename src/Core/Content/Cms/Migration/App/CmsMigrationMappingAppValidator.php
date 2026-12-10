<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration\App;

use Shopware\Core\Content\Cms\CmsException;
use Shopware\Core\Content\Cms\Migration\Mapping\YamlCmsMigrationMappingLoader;
use Shopware\Core\Framework\App\Manifest\Manifest;
use Shopware\Core\Framework\App\Validation\AbstractManifestValidator;
use Shopware\Core\Framework\App\Validation\Error\Error;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;

/**
 * Rejects an app whose CMS migration mappings are invalid, on install and in `app:validate`.
 *
 * @internal only for use by the app-system
 */
#[Package('discovery')]
class CmsMigrationMappingAppValidator extends AbstractManifestValidator
{
    public function __construct(private readonly YamlCmsMigrationMappingLoader $loader)
    {
    }

    /**
     * @return list<Error>
     */
    public function validate(Manifest $manifest, Context $context): array
    {
        try {
            $this->loader->loadDirectory($manifest->getPath() . '/' . YamlCmsMigrationMappingLoader::DIRECTORY);
        } catch (CmsException $exception) {
            return [new CmsMigrationMappingSchemaError($exception->getMessage())];
        }

        return [];
    }
}
