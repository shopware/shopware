<?php declare(strict_types=1);

namespace Shopware\Administration\Dashboard\News;

use Psr\Clock\ClockInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Store\Authentication\LocaleProvider;

/**
 * @internal
 *
 * @phpstan-import-type Action from DashboardNewsItemFilter
 *
 * @phpstan-type NewsItem array{id: string, type: string, startDate: string, action: Action, imageUrl?: string, category?: string, source?: string, title: string, text: string, ctaLabel?: string, imageAlt?: string}
 */
#[Package('after-sales')]
readonly class DashboardNewsService
{
    private const FALLBACK_LANGUAGE = 'en';

    public function __construct(
        private bool $enabled,
        private DashboardNewsFeedClient $feedClient,
        private DashboardNewsItemFilter $itemFilter,
        private LocaleProvider $localeProvider,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<NewsItem>
     */
    public function getItems(Context $context): array
    {
        if (!$this->enabled || !Feature::isActive('DASHBOARD_NEWS')) {
            return [];
        }

        $visibleItems = $this->itemFilter->filter($this->feedClient->getItems(), \DateTimeImmutable::createFromInterface($this->clock->now()));
        if ($visibleItems === []) {
            return [];
        }

        $locale = $this->localeProvider->getLocaleFromContext($context);
        $language = explode('-', $locale)[0];

        $items = [];
        foreach ($visibleItems as $item) {
            $translation = $item['translations'][$locale] ?? $item['translations'][$language] ?? $item['translations'][self::FALLBACK_LANGUAGE] ?? null;
            if ($translation === null) {
                continue;
            }

            unset($item['translations'], $item['endDate']);

            $items[] = [...$item, ...$translation];
        }

        usort($items, static fn (array $a, array $b): int => new \DateTimeImmutable($b['startDate']) <=> new \DateTimeImmutable($a['startDate']));

        return $items;
    }
}
