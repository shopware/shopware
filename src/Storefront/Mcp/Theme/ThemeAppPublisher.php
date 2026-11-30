<?php declare(strict_types=1);

namespace Shopware\Storefront\Mcp\Theme;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Adapter\Cache\CacheClearer;
use Shopware\Core\Framework\App\AppStorage;
use Shopware\Core\Framework\App\Source\SourceResolver;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Plugin\PluginManagementService;
use Shopware\Core\Framework\Store\Services\AbstractExtensionLifecycle;
use Shopware\Core\Framework\Store\StoreException;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\Theme\ThemeService;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Lock\LockFactory;
use Twig\Environment;
use Twig\Error\SyntaxError;
use Twig\Source;

/**
 * @internal
 */
#[Package('discovery')]
final readonly class ThemeAppPublisher
{
    public function __construct(
        private PluginManagementService $uploads,
        private AbstractExtensionLifecycle $extensions,
        private AppStorage $apps,
        private SourceResolver $sources,
        private ThemeService $themes,
        private SystemConfigService $config,
        private Connection $connection,
        private LockFactory $locks,
        private CacheClearer $cacheClearer,
        private string $environment,
        private Environment $twig,
    ) {
    }

    /**
     * @return array{status: string, themeId?: string}
     */
    public function publish(ThemeAppDraft $draft, string $channel, Context $context): array
    {
        $name = $draft->technicalName();
        $lock = $this->locks->createLock('mcp-theme-app-' . $name);
        if (!$lock->acquire()) {
            return ['status' => 'busy'];
        }

        try {
            $app = $this->apps->findByName($name, $context);
            if ($app === null) {
                $this->upload($draft, $context);
                // A decorated private-app upload may also install the app.
                $app = $this->apps->findByName($name, $context);
                if ($app === null) {
                    $this->extensions->install('app', $name, $context);
                }
            } elseif (!$draft->matchesDirectory($this->sources->filesystemForApp($app)->path())) {
                throw StoreException::extensionInstallException('The installed app differs from this draft. Choose another theme name or review the installed files.');
            }

            if (!$app?->isActive()) {
                foreach ($draft->templates as $template) {
                    try {
                        $this->twig->parse($this->twig->tokenize(new Source($template['source'], $template['path'])));
                    } catch (SyntaxError $error) {
                        throw StoreException::extensionInstallException(\sprintf('%s:%d: %s', $template['path'], $error->getTemplateLine(), $error->getRawMessage()));
                    }
                }
                $this->extensions->activate('app', $name, $context);
                // The dev Twig filesystem loader registers active app namespaces at container build time.
                if ($this->environment === 'dev') {
                    $this->cacheClearer->clearContainerCache();
                }
            }

            $state = $this->status($name, $channel);
            if (!isset($state['themeId'])) {
                throw StoreException::extensionInstallException('The active theme app did not register its theme.');
            }

            if ($state['status'] === 'published' || $state['status'] === 'compiling') {
                return $state;
            }

            $context->state(fn () => $this->themes->assignTheme($state['themeId'], $channel, $context), ThemeService::STATE_DEFER_ASSIGNMENT);

            return $this->status($name, $channel);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{status: string, themeId?: string}
     */
    public function status(string $name, string $channel): array
    {
        $themeId = $this->connection->fetchOne('SELECT LOWER(HEX(id)) FROM theme WHERE technical_name = ?', [$name]);
        if (!\is_string($themeId)) {
            return ['status' => 'draft'];
        }
        $live = (bool) $this->connection->fetchOne('SELECT 1 FROM theme_sales_channel WHERE sales_channel_id = ? AND theme_id = ?', [Uuid::fromHexToBytes($channel), Uuid::fromHexToBytes($themeId)]);
        $pending = $this->config->getString(ThemeService::CONFIG_KEY_PENDING_THEME, $channel);

        $status = match (true) {
            $pending !== '' && $pending !== $themeId => 'otherThemeSelected',
            $live => 'published',
            $pending === $themeId => 'compiling',
            default => 'unassigned',
        };

        return ['themeId' => $themeId, 'status' => $status];
    }

    private function upload(ThemeAppDraft $draft, Context $context): void
    {
        $fs = new Filesystem();
        $path = $fs->tempnam(sys_get_temp_dir(), 'theme-app-');
        try {
            $archive = new \ZipArchive();
            if ($archive->open($path, \ZipArchive::OVERWRITE) !== true) {
                throw StoreException::extensionInstallException('Could not open the temporary theme archive.');
            }
            $name = $draft->technicalName();
            foreach ($draft->files() as $file => $contents) {
                if (!$archive->addFromString($name . '/' . $file, $contents)) {
                    throw StoreException::extensionInstallException('Could not add a file to the theme archive.');
                }
            }
            if (!$archive->close()) {
                throw StoreException::extensionInstallException('Could not finish the theme archive.');
            }
            // Symfony's local-file mode accepts this server-generated archive as an upload.
            $file = new UploadedFile($path, $name . '.zip', 'application/zip', test: true);
            $this->uploads->uploadPlugin($file, $context);
        } finally {
            $fs->remove($path);
        }
    }
}
