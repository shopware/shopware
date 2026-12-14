<?php declare(strict_types=1);

namespace Shopware\Core\System\Snippet\Service;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Uri;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\Snippet\Struct\TranslationConfig;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Decides where the translations of this Shopware installation are read from.
 * The newest translations follow the Shopware development, so a released Shopware version reads the package that was
 * published for its own release instead. Versions that are not a release, like a development version, read the newest
 * translations.
 *
 * @internal
 */
#[Package('discovery')]
class TranslationSourceResolver
{
    final public const USE_RELEASE_PACKAGE_CONFIG = 'core.translation.useReleasePackage';

    private const CACHE_KEY = 'shopware.translation.source_package.';

    private const CACHE_TTL = 86400;

    private const PENDING_CACHE_TTL = 900;

    private const NEWEST_TRANSLATIONS = '';

    private const METADATA_FILE = 'crowdin-metadata.json';

    public function __construct(
        private readonly TranslationConfig $config,
        private readonly ClientInterface $client,
        private readonly CacheInterface $cache,
        private readonly string $shopwareVersion,
        private readonly bool $releasePackageEnforced,
        private readonly SystemConfigService $systemConfigService,
    ) {
    }

    /**
     * @return string|null the package to read from, null for the newest translations
     */
    public function getPackage(): ?string
    {
        if ($this->getReleasePackage() === null || !$this->usesReleasePackage()) {
            return null;
        }

        return $this->getPublishedPackage();
    }

    /**
     * @return bool whether the installation can choose between the newest translations and those of its release
     */
    public function isSelectable(): bool
    {
        return $this->getReleasePackage() !== null && !$this->releasePackageEnforced;
    }

    /**
     * @return string|null the package of the installed Shopware release, null when the installed version is not a
     *                     release or no package files URL is configured, for example with a custom repository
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
            return $this->systemConfigService->get(self::USE_RELEASE_PACKAGE_CONFIG) !== false;
        } catch (\Throwable) {
            // Translations are also downloaded without a database, for example while building a deployment artifact
            return true;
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
        return $this->getPackageFilesUrl(self::METADATA_FILE) ?? $this->config->metadataUrl;
    }

    private function getPackageFilesUrl(string $path): ?Uri
    {
        $package = $this->getPackage();

        if ($package === null) {
            return null;
        }

        return $this->buildPackageFilesUrl($package, $path);
    }

    private function buildPackageFilesUrl(string $package, string $path): Uri
    {
        return new Uri(rtrim((string) $this->config->packageFilesUrl, '/') . '/' . $package . '/' . $path);
    }

    /**
     * A package is published up to a day after its Shopware release, so the newest package below the installed
     * version stands in for it until then. The answer is kept so one operation reads one source.
     */
    private function getPublishedPackage(): ?string
    {
        $package = $this->cache->get(self::CACHE_KEY . $this->shopwareVersion, function (ItemInterface $item): string {
            $candidates = $this->getPackageCandidates();
            $releasePackage = $candidates[0];

            $item->expiresAfter(self::PENDING_CACHE_TTL);

            foreach ($candidates as $candidate) {
                try {
                    $published = $this->isPublished($candidate);
                } catch (GuzzleException) {
                    /**
                     * Not knowing the published packages must not make a release read the newest translations.
                     * The candidates before this one are known to be missing, so it is the best guess.
                     */
                    return $candidate;
                }

                if (!$published) {
                    continue;
                }

                if ($candidate === $releasePackage) {
                    $item->expiresAfter(self::CACHE_TTL);
                }

                return $candidate;
            }

            return self::NEWEST_TRANSLATIONS;
        });

        return $package === self::NEWEST_TRANSLATIONS ? null : $package;
    }

    /**
     * All patch versions of a minor share their translations, so the first release of the own minor and of the minor
     * before it are the newest packages below the installed version.
     *
     * @return non-empty-list<string>
     */
    private function getPackageCandidates(): array
    {
        [$generation, $major, $minor, $patch] = explode('.', $this->shopwareVersion);

        $candidates = ['v' . $this->shopwareVersion];

        if ((int) $patch > 0) {
            $candidates[] = \sprintf('v%s.%s.%s.0', $generation, $major, $minor);
        }

        if ((int) $minor > 0) {
            $candidates[] = \sprintf('v%s.%s.%d.0', $generation, $major, (int) $minor - 1);
        }

        return $candidates;
    }

    private function isPublished(string $package): bool
    {
        try {
            $response = $this->client->request('HEAD', $this->buildPackageFilesUrl($package, self::METADATA_FILE));
        } catch (ClientException $e) {
            if ($e->getResponse()->getStatusCode() === Response::HTTP_NOT_FOUND) {
                return false;
            }

            throw $e;
        }

        return $response->getStatusCode() !== Response::HTTP_NOT_FOUND;
    }
}
