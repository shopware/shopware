<?php

declare(strict_types=1);

namespace Shopware\Storefront\Theme\ScheduledTask;

use Doctrine\DBAL\Connection;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\FilesystemReader;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Shopware\Storefront\Theme\AbstractThemePathBuilder;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @internal
 */
#[AsMessageHandler(handles: DeleteThemeFilesTask::class)]
#[Package('framework')]
final class DeleteThemeFilesTaskHandler extends ScheduledTaskHandler
{
    private const RETIRED_MARKER_FILE = '.retired';

    /**
     * @param EntityRepository<ScheduledTaskCollection> $scheduledTaskRepository
     */
    public function __construct(
        EntityRepository $scheduledTaskRepository,
        LoggerInterface $exceptionLogger,
        private readonly Connection $connection,
        private readonly FilesystemOperator $themeFileSystem,
        private readonly CacheInvalidator $cacheInvalidator,
        private readonly AbstractThemePathBuilder $themePathBuilder,
    ) {
        parent::__construct($scheduledTaskRepository, $exceptionLogger);
    }

    public function run(): void
    {
        $usedThemePaths = $this->getUsedThemePaths();

        $graceBoundary = (new \DateTimeImmutable())->modify('-24 hours')->getTimestamp();

        foreach ($this->themeFileSystem->listContents('theme') as $themeDirectory) {
            if (!$themeDirectory->isDir()) {
                continue;
            }

            $themePath = $themeDirectory->path();
            $markerPath = $themePath . \DIRECTORY_SEPARATOR . self::RETIRED_MARKER_FILE;

            if (\in_array($themePath, $usedThemePaths, true)) {
                if ($this->themeFileSystem->fileExists($markerPath)) {
                    $this->themeFileSystem->delete($markerPath);
                }

                continue;
            }

            $retiredAt = $this->getRetiredAt($markerPath);
            if ($retiredAt === null) {
                $newestFileTimestamp = $this->getNewestFileTimestamp($themePath);
                if ($newestFileTimestamp === null || $newestFileTimestamp <= $graceBoundary) {
                    $this->themeFileSystem->write($markerPath, (string) (new \DateTimeImmutable())->getTimestamp());
                }

                continue;
            }

            if ($retiredAt > $graceBoundary) {
                continue;
            }

            $this->themeFileSystem->deleteDirectory($themePath);
            $this->cacheInvalidator->invalidate(['theme_scripts_' . $themePath]);
        }
    }

    /**
     * @return list<string>
     */
    private function getUsedThemePaths(): array
    {
        $salesChannelThemeMappings = $this->connection->fetchAllAssociative(
            'SELECT LOWER(HEX(sales_channel_id)) AS salesChannelId, LOWER(HEX(theme_id)) AS themeId
             FROM theme_sales_channel'
        );

        $themePaths = [];
        foreach (array_unique(array_column($salesChannelThemeMappings, 'themeId')) as $themeId) {
            // Add path with themeId (for assets)
            $themePaths[] = 'theme' . \DIRECTORY_SEPARATOR . $themeId;
        }

        foreach ($salesChannelThemeMappings as $salesChannelThemeMapping) {
            // Add path with themePrefix (for CSS and JS files)
            $themePaths[] = 'theme' . \DIRECTORY_SEPARATOR . $this->themePathBuilder->assemblePath($salesChannelThemeMapping['salesChannelId'], $salesChannelThemeMapping['themeId']);
        }

        return $themePaths;
    }

    private function getRetiredAt(string $markerPath): ?int
    {
        if (!$this->themeFileSystem->fileExists($markerPath)) {
            return null;
        }

        $content = trim($this->themeFileSystem->read($markerPath));

        return ctype_digit($content) ? (int) $content : null;
    }

    private function getNewestFileTimestamp(string $themePath): ?int
    {
        $newest = null;
        foreach ($this->themeFileSystem->listContents($themePath, FilesystemReader::LIST_DEEP) as $file) {
            if (!$file->isFile()) {
                continue;
            }

            $lastModified = $file->lastModified();
            if ($lastModified !== null && ($newest === null || $lastModified > $newest)) {
                $newest = $lastModified;
            }
        }

        return $newest;
    }
}
