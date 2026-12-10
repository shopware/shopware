<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration\Mapping;

use Shopware\Core\Content\Cms\CmsException;
use Shopware\Core\Framework\App\AppCollection;
use Shopware\Core\Framework\App\AppEntity;
use Shopware\Core\Framework\App\Source\SourceResolver;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Sorting\FieldSorting;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Filesystem;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Loads the mapping files of core, then every bundle and plugin and, in the dev environment, every active app,
 * so a later mapping of the same type replaces an earlier one. A mapping is a YAML file named after the old type
 * under `Resources/cms-migration/{elements,blocks}/`.
 *
 * @internal
 *
 * @phpstan-import-type Mappings from AbstractCmsMigrationMappingLoader
 */
#[Package('discovery')]
class YamlCmsMigrationMappingLoader extends AbstractCmsMigrationMappingLoader
{
    public const DIRECTORY = 'Resources/cms-migration';

    /**
     * @param EntityRepository<AppCollection> $appRepository
     * @param array<string, array{path: string}> $bundlesMetadata active plugins included, they are kernel bundles
     */
    public function __construct(
        private readonly CmsMigrationMappingValidator $validator,
        private readonly EntityRepository $appRepository,
        private readonly SourceResolver $sourceResolver,
        private readonly array $bundlesMetadata,
        private readonly string $environment,
        private readonly string $coreDirectory = __DIR__ . '/../' . self::DIRECTORY,
    ) {
    }

    public function load(): array
    {
        $directories = [$this->coreDirectory];
        foreach ($this->bundlesMetadata as $bundle) {
            $directories[] = $bundle['path'] . '/' . self::DIRECTORY;
        }

        if ($this->environment === 'dev') {
            foreach ($this->activeApps() as $app) {
                $directories[] = $this->sourceResolver->filesystemForApp($app)->path(self::DIRECTORY);
            }
        }

        $mappings = [];
        foreach ($directories as $directory) {
            foreach ($this->loadDirectory($directory) as $kind => $byType) {
                $mappings[$kind] = [...$mappings[$kind] ?? [], ...$byType];
            }
        }

        return $mappings;
    }

    /**
     * The validated mappings of one `cms-migration` directory, also read by the app persister and validator.
     *
     * @return Mappings
     */
    public function loadDirectory(string $directory): array
    {
        $filesystem = new Filesystem($directory);
        $mappings = [];
        foreach (CmsMigrationMappingKind::cases() as $kind) {
            if (!$filesystem->has($kind->value)) {
                continue;
            }

            foreach ([...$filesystem->findFiles('*.yaml', $kind->value), ...$filesystem->findFiles('*.yml', $kind->value)] as $file) {
                try {
                    $mapping = Yaml::parse($file->getContents());
                } catch (ParseException $exception) {
                    throw CmsException::migrationInvalidMapping($file->getPathname(), '', 'invalid YAML: ' . $exception->getMessage());
                }

                $mappings[$kind->value][$file->getFilenameWithoutExtension()] = $this->validator->validate($mapping, $file->getPathname(), $kind === CmsMigrationMappingKind::Block);
            }
        }

        return $mappings;
    }

    /**
     * @return list<AppEntity>
     */
    private function activeApps(): array
    {
        $criteria = (new Criteria())
            ->addFilter(new EqualsFilter('active', true))
            ->addSorting(new FieldSorting('createdAt'));

        return array_values($this->appRepository->search($criteria, Context::createDefaultContext())->getEntities()->getElements());
    }
}
