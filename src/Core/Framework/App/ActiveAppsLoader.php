<?php declare(strict_types=1);

namespace Shopware\Core\Framework\App;

use Doctrine\DBAL\Connection;
use Shopware\Core\DevOps\Environment\EnvironmentHelper;
use Shopware\Core\Framework\App\Lifecycle\AppLoader;
use Shopware\Core\Framework\App\Manifest\Manifest;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\IOStreamHelper;
use Symfony\Component\Filesystem\Path;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @internal only for use by the app-system
 *
 * @phpstan-type App array{name: string, path: string, author: string|null, selfManaged: bool, version: string}
 */
#[Package('framework')]
class ActiveAppsLoader implements ResetInterface
{
    /**
     * @var array<App>|null
     */
    private ?array $activeApps = null;

    /**
     * @var array<string, list<string>>|null
     */
    private ?array $templatePathsByAppName = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly AppLoader $appLoader,
        private readonly string $projectDir
    ) {
    }

    /**
     * @return array<App>
     */
    public function getActiveApps(): array
    {
        if ($this->activeApps === null) {
            $this->activeApps = $this->loadApps();
        }

        return $this->activeApps;
    }

    /**
     * @return array<string, list<string>>
     */
    public function getTemplatePathsByAppName(): array
    {
        if ($this->templatePathsByAppName !== null) {
            return $this->templatePathsByAppName;
        }

        /** @var list<array{name: string, template_path: string}> $templateRows */
        $templateRows = $this->connection->fetchAllAssociative('
            SELECT `app`.`name`, `app_template`.`path` AS `template_path`
            FROM `app`
            INNER JOIN `app_template` ON `app_template`.`app_id` = `app`.`id` AND `app_template`.`active` = 1
            WHERE `app`.`active` = 1
        ');

        $templatePathsByAppName = [];
        foreach ($templateRows as $templateRow) {
            $templatePath = $templateRow['template_path'];
            $templatePathsByAppName[$templateRow['name']][$templatePath] = $templatePath;
        }

        $sortedTemplatePathsByAppName = [];
        foreach ($templatePathsByAppName as $appName => $templatePaths) {
            $templatePaths = array_values($templatePaths);
            sort($templatePaths);
            $sortedTemplatePathsByAppName[$appName] = $templatePaths;
        }

        return $this->templatePathsByAppName = $sortedTemplatePathsByAppName;
    }

    public function reset(): void
    {
        $this->activeApps = null;
        $this->templatePathsByAppName = null;
    }

    public function hasRegisteredApps(): bool
    {
        return $this->connection->fetchOne('SELECT 1 FROM `app` WHERE `app_secret` IS NOT NULL LIMIT 1') !== false;
    }

    /**
     * @return array<App>
     */
    private function loadApps(): array
    {
        try {
            $data = $this->connection->fetchAllAssociative('
                SELECT `name`, `path`, `author`, `self_managed`, `version`
                FROM `app`
                WHERE `active` = 1
            ');

            return array_map(static fn (array $app): array => [
                'name' => $app['name'],
                'path' => $app['path'],
                'author' => $app['author'],
                'selfManaged' => (bool) $app['self_managed'],
                'version' => $app['version'],
            ], $data);
        } catch (\Throwable $e) {
            if (!EnvironmentHelper::getVariable('TESTS_RUNNING')) {
                $message = 'Falling back to load local apps.';

                if (EnvironmentHelper::isCiMode()) {
                    $message = 'Apps could not be loaded (Most likely DB services are not available in CI environments by design). ' . $message;
                } else {
                    $message = 'Warning: Failed to load apps. ' . $message;
                }

                IOStreamHelper::writeError($message, $e);
            }

            return array_map(fn (Manifest $manifest): array => [
                'name' => $manifest->getMetadata()->getName(),
                'path' => Path::makeRelative($manifest->getPath(), $this->projectDir),
                'author' => $manifest->getMetadata()->getAuthor(),
                'selfManaged' => false,
                'version' => $manifest->getMetadata()->getVersion(),
            ], $this->appLoader->load());
        }
    }
}
