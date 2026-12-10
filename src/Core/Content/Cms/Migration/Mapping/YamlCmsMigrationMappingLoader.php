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
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Loads the mapping files of core, then every bundle and plugin and, in the dev environment, every active app,
 * so a later mapping of the same element type replaces an earlier one. A mapping is a YAML file named after the old
 * element type in `Resources/cms-migration/`.
 *
 * @internal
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
        private readonly CmsMigrationMappingSerializer $serializer,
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
            // array_replace keeps the key of a mapping named like a number, which a spread would renumber.
            $mappings = array_replace($mappings, array_map($this->serializer->denormalize(...), $this->readDirectory($directory)));
        }

        return $mappings;
    }

    /**
     * The validated mappings of one `cms-migration` directory as their files hold them, also read by the app persister,
     * which stores them as written, and the app validator.
     *
     * @return array<array-key, array<array-key, mixed>> keyed by the old element type, an int key for a type named like a number
     */
    public function readDirectory(string $directory): array
    {
        $mappings = [];
        foreach ($this->files($directory) as $file) {
            $mapping = $this->parse($file);
            $this->validator->validate($mapping, $file->getPathname());
            $mappings[$file->getFilenameWithoutExtension()] = $mapping;
        }

        return $mappings;
    }

    /**
     * @return array<SplFileInfo>
     */
    private function files(string $directory): array
    {
        $filesystem = new Filesystem($directory);
        if (!$filesystem->has()) {
            return [];
        }

        return [...$filesystem->findFiles('*.yaml', ''), ...$filesystem->findFiles('*.yml', '')];
    }

    private function parse(SplFileInfo $file): mixed
    {
        try {
            return Yaml::parse($file->getContents());
        } catch (ParseException $exception) {
            throw CmsException::migrationInvalidMapping($file->getPathname(), '', 'invalid YAML: ' . $exception->getMessage());
        }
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
