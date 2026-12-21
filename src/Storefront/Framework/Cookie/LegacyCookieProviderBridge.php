<?php declare(strict_types=1);

namespace Shopware\Storefront\Framework\Cookie;

use Shopware\Core\Content\Cookie\CookieException;
use Shopware\Core\Content\Cookie\Event\CookieGroupCollectEvent;
use Shopware\Core\Content\Cookie\Service\CookieProvider as CoreCookieProvider;
use Shopware\Core\Content\Cookie\Struct\CookieEntry;
use Shopware\Core\Content\Cookie\Struct\CookieEntryCollection;
use Shopware\Core\Content\Cookie\Struct\CookieGroup;
use Shopware\Core\Content\Cookie\Struct\CookieGroupCollection;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Storefront\DependencyInjection\LegacyCookieProviderBridgePass;

/**
 * @internal
 *
 * Keeps extensions working that still decorate the deprecated {@see CookieProviderInterface}.
 * The Core cookie provider only knows the {@see CookieGroupCollectEvent}.
 * This listener runs first and rebuilds the collected cookie groups from the legacy provider chain,
 * with the same conversion the Core cookie provider used before, so later listeners see the same groups as before.
 * Each decorator is reported at container build by {@see LegacyCookieProviderBridgePass}.
 *
 * Remove together with {@see CookieProviderInterface} in v6.9.0.0.
 *
 * @phpstan-import-type CookieGroupArray from CookieProviderInterface
 */
#[Package('discovery')]
class LegacyCookieProviderBridge
{
    public function __construct(
        private readonly CookieProviderInterface $legacyCookieProvider,
        private readonly SystemConfigService $systemConfigService,
    ) {
    }

    public function __invoke(CookieGroupCollectEvent $event): void
    {
        $legacyCookieGroups = Feature::silent('v6.9.0.0', fn (): array => $this->legacyCookieProvider->getCookieGroups());

        $cookieGroups = $event->cookieGroupCollection;
        $cookieGroups->clear();
        $this->convertLegacyCookies($cookieGroups, $legacyCookieGroups);

        // The conversion adds the video entries again, which the Core cookie provider removed before the event
        $this->removeHiddenVideoEntries($cookieGroups, $event->getSalesChannelContext()->getSalesChannelId());
    }

    private function removeHiddenVideoEntries(CookieGroupCollection $cookieGroups, string $salesChannelId): void
    {
        $entries = $cookieGroups->get(CoreCookieProvider::SNIPPET_NAME_COOKIE_GROUP_COMFORT_FEATURES)?->getEntries();
        if ($entries === null) {
            return;
        }

        if ($this->systemConfigService->getBool('core.basicInformation.hideYoutubeVideoCookieEntry', $salesChannelId)) {
            $entries->remove('youtube-video');
        }

        if ($this->systemConfigService->getBool('core.basicInformation.hideVimeoVideoCookieEntry', $salesChannelId)) {
            $entries->remove('vimeo-video');
        }
    }

    /**
     * @param list<CookieGroupArray> $legacyCookieGroups
     */
    private function convertLegacyCookies(CookieGroupCollection $cookieGroupCollection, array $legacyCookieGroups): void
    {
        foreach ($legacyCookieGroups as $legacyCookieGroup) {
            $snippetName = $legacyCookieGroup['snippet_name'] ?? null;
            if (!\is_string($snippetName)) {
                Feature::silent('v6.9.0.0', static fn (): never => throw CookieException::invalidLegacyCookieGroupProvided($legacyCookieGroup));
            }

            $cookieGroup = $cookieGroupCollection->get($snippetName);
            if ($cookieGroup === null) {
                $cookieGroup = new CookieGroup($snippetName);
                $cookieGroupCollection->add($cookieGroup);
            }

            if (\array_key_exists('snippet_description', $legacyCookieGroup)) {
                $description = (string) $legacyCookieGroup['snippet_description'];
                $cookieGroup->description = $description !== '' ? $description : null;
            }

            if (\array_key_exists('cookie', $legacyCookieGroup)) {
                $cookie = (string) $legacyCookieGroup['cookie'];
                $cookieGroup->setCookie($cookie !== '' ? $cookie : null);
            }

            if (\array_key_exists('value', $legacyCookieGroup)) {
                $value = (string) $legacyCookieGroup['value'];
                $cookieGroup->value = $value !== '' ? $value : null;
            }

            if (isset($legacyCookieGroup['expiration'])) {
                $cookieGroup->expiration = (int) $legacyCookieGroup['expiration'];
            }

            if (isset($legacyCookieGroup['isRequired'])) {
                $cookieGroup->isRequired = (bool) $legacyCookieGroup['isRequired'];
            }

            if (\array_key_exists('entries', $legacyCookieGroup)) {
                $cookieEntries = $cookieGroup->getEntries();
                if ($cookieEntries === null) {
                    $cookieEntries = new CookieEntryCollection();
                    $cookieGroup->setEntries($cookieEntries);
                }

                foreach ($legacyCookieGroup['entries'] as $entry) {
                    $cookie = $entry['cookie'] ?? null;
                    if (!\is_string($cookie)) {
                        Feature::silent('v6.9.0.0', static fn (): never => throw CookieException::invalidLegacyCookieEntryProvided($entry));
                    }
                    $cookieEntry = new CookieEntry($cookie);

                    if (\array_key_exists('snippet_name', $entry)) {
                        $name = (string) $entry['snippet_name'];
                        $cookieEntry->name = $name !== '' ? $name : null;
                    }

                    if (\array_key_exists('snippet_description', $entry)) {
                        $description = (string) $entry['snippet_description'];
                        $cookieEntry->description = $description !== '' ? $description : null;
                    }

                    if (\array_key_exists('value', $entry)) {
                        $value = (string) $entry['value'];
                        $cookieEntry->value = $value !== '' ? $value : null;
                    }

                    if (isset($entry['expiration'])) {
                        $cookieEntry->expiration = (int) $entry['expiration'];
                    }

                    if (isset($entry['hidden'])) {
                        $cookieEntry->hidden = (bool) $entry['hidden'];
                    }

                    $cookieEntries->add($cookieEntry);
                }
            }
        }
    }
}
