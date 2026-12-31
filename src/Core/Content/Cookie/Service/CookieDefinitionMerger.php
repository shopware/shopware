<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cookie\Service;

use Shopware\Core\Content\Cookie\Struct\CookieEntry;
use Shopware\Core\Content\Cookie\Struct\CookieEntryCollection;
use Shopware\Core\Content\Cookie\Struct\CookieGroup;
use Shopware\Core\Content\Cookie\Struct\CookieGroupCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Merges cookies declared in the XML files of apps and plugins into the cookie groups.
 * Cookies whose conditions do not match the config of the sales channel are left out.
 *
 * @internal
 *
 * @phpstan-type CookieEntryDefinition array{snippet_name?: string, snippet_description?: string, cookie: string, value?: string, expiration?: string, when_config?: string, when_not_empty?: string}
 * @phpstan-type CookieDefinition array{snippet_name: string, snippet_description?: string, cookie?: string, value?: string, expiration?: string, entries?: list<CookieEntryDefinition>, when_config?: string, when_not_empty?: string}
 */
#[Package('discovery')]
final class CookieDefinitionMerger
{
    /**
     * Values of the `group` attribute mapped to the groups provided by core.
     */
    public const CORE_GROUPS = [
        'required' => CookieProvider::SNIPPET_NAME_COOKIE_GROUP_REQUIRED,
        'statistical' => CookieProvider::SNIPPET_NAME_COOKIE_GROUP_STATISTICAL,
        'comfort' => CookieProvider::SNIPPET_NAME_COOKIE_GROUP_COMFORT_FEATURES,
        'marketing' => CookieProvider::SNIPPET_NAME_COOKIE_GROUP_MARKETING,
    ];

    public function __construct(
        private readonly SystemConfigService $systemConfigService,
    ) {
    }

    /**
     * @param list<CookieDefinition> $definitions
     */
    public function merge(CookieGroupCollection $cookieGroupCollection, array $definitions, string $salesChannelId): void
    {
        foreach ($definitions as $definition) {
            if (!$this->matches($definition, $salesChannelId)) {
                continue;
            }

            $entries = null;
            if (isset($definition['entries'])) {
                $entries = array_values(array_filter(
                    $definition['entries'],
                    fn (array $entry): bool => $this->matches($entry, $salesChannelId),
                ));

                if ($entries === [] && $definition['entries'] !== []) {
                    continue;
                }
            }

            $cookieGroup = $cookieGroupCollection->get($definition['snippet_name']);
            if ($cookieGroup === null) {
                $cookieGroup = new CookieGroup($definition['snippet_name']);
                $cookieGroupCollection->add($cookieGroup);
            }

            if (\array_key_exists('snippet_description', $definition)) {
                $cookieGroup->description = $definition['snippet_description'];
            }

            if (\array_key_exists('cookie', $definition)) {
                $cookieGroup->setCookie($definition['cookie']);
            }

            if (\array_key_exists('value', $definition)) {
                $cookieGroup->value = $definition['value'];
            }

            if (\array_key_exists('expiration', $definition)) {
                $cookieGroup->expiration = (int) $definition['expiration'];
            }

            if ($entries !== null) {
                $this->mergeEntries($cookieGroup, $entries);
            }
        }
    }

    /**
     * @param list<CookieEntryDefinition> $entries
     */
    private function mergeEntries(CookieGroup $cookieGroup, array $entries): void
    {
        $cookieEntries = $cookieGroup->getEntries();
        if ($cookieEntries === null) {
            $cookieEntries = new CookieEntryCollection();
            $cookieGroup->setEntries($cookieEntries);
        }

        foreach ($entries as $entry) {
            $cookieEntry = new CookieEntry($entry['cookie']);

            if (\array_key_exists('snippet_name', $entry)) {
                $cookieEntry->name = $entry['snippet_name'];
            }

            if (\array_key_exists('snippet_description', $entry)) {
                $cookieEntry->description = $entry['snippet_description'];
            }

            if (\array_key_exists('value', $entry)) {
                $cookieEntry->value = $entry['value'];
            }

            if (\array_key_exists('expiration', $entry)) {
                $cookieEntry->expiration = (int) $entry['expiration'];
            }

            $cookieEntries->add($cookieEntry);
        }
    }

    /**
     * @param CookieDefinition|CookieEntryDefinition $definition
     */
    private function matches(array $definition, string $salesChannelId): bool
    {
        if (isset($definition['when_config']) && !$this->systemConfigService->getBool($definition['when_config'], $salesChannelId)) {
            return false;
        }

        if (!isset($definition['when_not_empty'])) {
            return true;
        }

        $value = $this->systemConfigService->get($definition['when_not_empty'], $salesChannelId);
        if (\is_string($value)) {
            $value = trim($value);
        }

        return !\in_array($value, [null, '', []], true);
    }
}
