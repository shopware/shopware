<?php declare(strict_types=1);

namespace Shopware\Core\System\Snippet\Service;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Uri;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\Snippet\Struct\TranslationConfig;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Decides where the translations of this Shopware installation are read from.
 * The newest translations follow the Shopware development, so an installation that is no longer on the newest
 * minor reads the package that was published for its own release instead.
 *
 * @internal
 */
#[Package('discovery')]
class TranslationSourceResolver
{
    final public const USE_RELEASE_PACKAGE_CONFIG = 'core.translation.useReleasePackage';

    private const CACHE_KEY = 'shopware.translation.source_package.';

    private const CACHE_TTL = 86400;

    private const FAILURE_CACHE_TTL = 900;

    private const SOURCE_LOCK = 'translation-source.lock';

    private const NEWEST_TRANSLATIONS = '';

    public function __construct(
        private readonly TranslationConfig $config,
        private readonly ClientInterface $client,
        private readonly CacheInterface $cache,
        private readonly string $shopwareVersion,
        private readonly bool $releasePackageEnforced,
        private readonly SystemConfigService $systemConfigService,
        private readonly FilesystemOperator $filesystem,
    ) {
    }

    /**
     * @return string|null the package to read from, null for the newest translations
     */
    public function getPackage(): ?string
    {
        $releasePackage = $this->getReleasePackage();

        if ($releasePackage === null) {
            return null;
        }

        if ($this->usesReleasePackage() || $this->isBehindNewestMinor($releasePackage)) {
            return $releasePackage;
        }

        return null;
    }

    /**
     * @return bool whether the installation can choose between the newest translations and those of its release
     */
    public function isSelectable(): bool
    {
        $releasePackage = $this->getReleasePackage();

        return $releasePackage !== null && !$this->releasePackageEnforced && !$this->isBehindNewestMinor($releasePackage);
    }

    /**
     * @return string|null the package of the installed Shopware release, null when the installation is no release
     */
    public function getReleasePackage(): ?string
    {
        if ($this->config->packageFilesUrl === null || preg_match('/^\d+(\.\d+){3}\z/', $this->shopwareVersion) !== 1) {
            return null;
        }

        return 'v' . $this->shopwareVersion;
    }

    public function isReleasePackageEnforced(): bool
    {
        return $this->releasePackageEnforced;
    }

    public function usesReleasePackage(): bool
    {
        if ($this->releasePackageEnforced) {
            return true;
        }

        try {
            return $this->systemConfigService->getBool(self::USE_RELEASE_PACKAGE_CONFIG);
        } catch (\Throwable) {
            // Translations are also downloaded without a database, for example while building a deployment artifact
            return false;
        }
    }

    public function useReleasePackage(bool $useReleasePackage): void
    {
        $this->systemConfigService->set(self::USE_RELEASE_PACKAGE_CONFIG, $useReleasePackage);
    }

    public function getRepositoryUrl(): Uri
    {
        return $this->getPackageFilesUrl('translations') ?? $this->config->repositoryUrl;
    }

    public function getMetadataUrl(): Uri
    {
        return $this->getPackageFilesUrl('crowdin-metadata.json') ?? $this->config->metadataUrl;
    }

    private function getPackageFilesUrl(string $path): ?Uri
    {
        $package = $this->getPackage();
        $filesUrl = $this->config->packageFilesUrl;

        if ($package === null || $filesUrl === null) {
            return null;
        }

        return new Uri(rtrim((string) $filesUrl, '/') . '/' . $package . '/' . $path);
    }

    private function isBehindNewestMinor(string $releasePackage): bool
    {
        if ($this->config->archivePackagesUrl === null) {
            return false;
        }

        $package = $this->cache->get(self::CACHE_KEY . $this->shopwareVersion, function (ItemInterface $item) use ($releasePackage): string {
            $item->expiresAfter(self::CACHE_TTL);

            if ($this->isKnownToBeBehind()) {
                return $releasePackage;
            }

            try {
                $behind = $this->isNewerMinorReleased();
            } catch (GuzzleException) {
                // Not knowing the released versions must not block translations, the answer is kept briefly so one operation reads one source
                $item->expiresAfter(self::FAILURE_CACHE_TTL);

                return self::NEWEST_TRANSLATIONS;
            }

            if ($behind) {
                $this->rememberBeingBehind($releasePackage);
            }

            return $behind ? $releasePackage : self::NEWEST_TRANSLATIONS;
        });

        return $package !== self::NEWEST_TRANSLATIONS;
    }

    /**
     * An installation behind the newest minor stays behind it. The answer is kept next to the translations, because
     * the cache forgets it with every cache clear and a failing check would then read the newest translations.
     */
    private function isKnownToBeBehind(): bool
    {
        try {
            $source = json_decode($this->filesystem->read($this->getSourcePath()), true, flags: \JSON_THROW_ON_ERROR);
        } catch (FilesystemException|\JsonException) {
            return false;
        }

        return \is_array($source) && ($source['shopwareVersion'] ?? null) === $this->shopwareVersion;
    }

    private function rememberBeingBehind(string $releasePackage): void
    {
        try {
            $this->filesystem->write($this->getSourcePath(), json_encode([
                'shopwareVersion' => $this->shopwareVersion,
                'package' => $releasePackage,
            ], \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT));
        } catch (FilesystemException) {
            // A filesystem that cannot be written must not block translations, the cache still holds the answer
        }
    }

    private function getSourcePath(): string
    {
        return Path::join(AbstractTranslationLoader::TRANSLATION_DIR, self::SOURCE_LOCK);
    }

    private function isNewerMinorReleased(): bool
    {
        [$generation, $major, $minor] = explode('.', $this->shopwareVersion);

        $newestOfMajor = $this->fetchNewestRelease(\sprintf('v%s.%s', $generation, $major));

        if ($newestOfMajor !== null) {
            $newestMinor = implode('.', \array_slice(explode('.', $newestOfMajor), 0, 3));

            if (version_compare($newestMinor, \sprintf('%s.%s.%s', $generation, $major, $minor), '>')) {
                return true;
            }
        }

        return $this->fetchNewestRelease(\sprintf('v%s.%d', $generation, (int) $major + 1)) !== null;
    }

    /**
     * @return string|null the newest Shopware release of the major the package follows, null when there is no such package
     */
    private function fetchNewestRelease(string $package): ?string
    {
        $packagesUrl = $this->config->archivePackagesUrl;

        if ($packagesUrl === null) {
            return null;
        }

        try {
            $response = $this->client->request('GET', rtrim((string) $packagesUrl, '/') . '/' . $package . '/manifest.json');
        } catch (ClientException $e) {
            if ($e->getResponse()->getStatusCode() === Response::HTTP_NOT_FOUND) {
                return null;
            }

            throw $e;
        }

        $manifest = json_decode($response->getBody()->getContents(), true);
        $version = \is_array($manifest) ? ($manifest['shopwareVersion'] ?? null) : null;

        return \is_string($version) && preg_match('/^\d+(\.\d+){3}\z/', $version) === 1 ? $version : null;
    }
}
