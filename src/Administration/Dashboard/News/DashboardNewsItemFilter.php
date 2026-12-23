<?php declare(strict_types=1);

namespace Shopware\Administration\Dashboard\News;

use Composer\Semver\Semver;
use Shopware\Core\Framework\App\ActiveAppsLoader;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\HtmlSanitizer;

/**
 * @internal
 *
 * @phpstan-type Action array{url: string}|array{route: string, params?: array<string, string>}
 * @phpstan-type Translation array{title: string, text: string, ctaLabel?: string, imageAlt?: string}
 * @phpstan-type Item array{id: string, type: string, startDate: string, action: Action, translations: array<string, Translation>, endDate?: string, imageUrl?: string, category?: string, source?: string}
 */
#[Package('after-sales')]
readonly class DashboardNewsItemFilter
{
    private const ID_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/D';
    private const DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/D';
    private const TYPE_HIGHLIGHT = 'highlight';
    private const TYPES = [self::TYPE_HIGHLIGHT, 'row'];
    private const CATEGORIES = ['release', 'product', 'ai', 'event'];

    /**
     * @param list<array{name: string, version: string|null, active: bool}> $pluginInfos
     */
    public function __construct(
        private string $shopwareVersion,
        private array $pluginInfos,
        private ActiveAppsLoader $activeAppsLoader,
        private HtmlSanitizer $htmlSanitizer,
    ) {
    }

    /**
     * @param list<mixed> $rawItems
     *
     * @return list<Item>
     */
    public function filter(array $rawItems, \DateTimeImmutable $now): array
    {
        $items = [];
        $ids = [];
        foreach ($rawItems as $rawItem) {
            $item = $this->validate($rawItem);
            if ($item === null || isset($ids[$item['id']])) {
                continue;
            }

            if (!$this->isCurrent($item, $now) || !$this->matchesAnyAudience($rawItem['audiences'] ?? null)) {
                continue;
            }

            $ids[$item['id']] = true;
            $items[] = $item;
        }

        return $items;
    }

    /**
     * @return Item|null
     */
    private function validate(mixed $rawItem): ?array
    {
        if (!\is_array($rawItem)) {
            return null;
        }

        $id = $rawItem['id'] ?? null;
        $type = $rawItem['type'] ?? null;
        $startDate = $rawItem['startDate'] ?? null;
        if (!\is_string($id) || preg_match(self::ID_PATTERN, $id) !== 1 || !\in_array($type, self::TYPES, true) || !$this->isDate($startDate)) {
            return null;
        }

        $action = $this->validateAction($rawItem['action'] ?? null);
        $translations = $this->validateTranslations($rawItem['translations'] ?? null);
        if ($action === null || $translations === []) {
            return null;
        }

        $item = [
            'id' => $id,
            'type' => $type,
            'startDate' => $startDate,
            'action' => $action,
            'translations' => $translations,
        ];

        if (\array_key_exists('endDate', $rawItem)) {
            if (!$this->isDate($rawItem['endDate'])) {
                return null;
            }

            $item['endDate'] = $rawItem['endDate'];
        }

        if ($type === self::TYPE_HIGHLIGHT || \array_key_exists('imageUrl', $rawItem)) {
            $imageUrl = $rawItem['imageUrl'] ?? null;
            if (!$this->isHttpsUrl($imageUrl)) {
                return null;
            }

            $item['imageUrl'] = $imageUrl;
        }

        $category = $rawItem['category'] ?? null;
        if (\in_array($category, self::CATEGORIES, true)) {
            $item['category'] = $category;
        }

        $source = $rawItem['source'] ?? null;
        if ($this->isFilledText($source)) {
            $item['source'] = $source;
        }

        return $item;
    }

    /**
     * @return Action|null
     */
    private function validateAction(mixed $action): ?array
    {
        if (!\is_array($action)) {
            return null;
        }

        if (array_keys($action) === ['url']) {
            return $this->isHttpsUrl($action['url']) ? ['url' => $action['url']] : null;
        }

        ['route' => $route, 'params' => $params] = $action + ['route' => null, 'params' => []];
        if (array_diff(array_keys($action), ['route', 'params']) !== [] || !$this->isName($route) || !$this->isTextMap($params)) {
            return null;
        }

        return $params === [] ? ['route' => $route] : ['route' => $route, 'params' => $params];
    }

    /**
     * @return array<string, Translation>
     */
    private function validateTranslations(mixed $rawTranslations): array
    {
        if (!\is_array($rawTranslations)) {
            return [];
        }

        $translations = [];
        foreach ($rawTranslations as $locale => $rawTranslation) {
            if (!\is_string($locale) || !\is_array($rawTranslation)) {
                continue;
            }

            $title = $rawTranslation['title'] ?? null;
            $text = $rawTranslation['text'] ?? null;
            $ctaLabel = $rawTranslation['ctaLabel'] ?? null;
            $imageAlt = $rawTranslation['imageAlt'] ?? null;
            if (!$this->isFilledText($title) || !$this->isFilledText($text)) {
                continue;
            }

            if (($ctaLabel !== null && !$this->isPlainText($ctaLabel)) || ($imageAlt !== null && !$this->isPlainText($imageAlt))) {
                continue;
            }

            $translation = ['title' => $title, 'text' => $text];
            if ($ctaLabel !== null && trim($ctaLabel) !== '') {
                $translation['ctaLabel'] = $ctaLabel;
            }

            if ($imageAlt !== null) {
                $translation['imageAlt'] = $imageAlt;
            }

            $translations[$locale] = $translation;
        }

        return $translations;
    }

    /**
     * @phpstan-assert-if-true string $value
     */
    private function isPlainText(mixed $value): bool
    {
        return \is_string($value) && $this->htmlSanitizer->stripTags($value) === $value;
    }

    /**
     * @phpstan-assert-if-true string $value
     */
    private function isFilledText(mixed $value): bool
    {
        return $this->isPlainText($value) && trim($value) !== '';
    }

    /**
     * @phpstan-assert-if-true string $value
     */
    private function isName(mixed $value): bool
    {
        return \is_string($value) && $value !== '';
    }

    /**
     * @phpstan-assert-if-true array<string, string> $value
     */
    private function isTextMap(mixed $value): bool
    {
        return \is_array($value) && array_all($value, static fn (mixed $text, int|string $key): bool => \is_string($key) && \is_string($text));
    }

    /**
     * @phpstan-assert-if-true string $value
     */
    private function isHttpsUrl(mixed $value): bool
    {
        $parts = \is_string($value) ? parse_url($value) : false;

        return $parts !== false && strtolower($parts['scheme'] ?? '') === 'https' && ($parts['host'] ?? '') !== '';
    }

    /**
     * @phpstan-assert-if-true string $value
     */
    private function isDate(mixed $value): bool
    {
        if (!\is_string($value) || preg_match(self::DATE_PATTERN, $value) !== 1) {
            return false;
        }

        // A date like 2026-02-30 parses with a warning and rolls over into March
        $date = date_parse($value);

        return $date['warning_count'] === 0 && $date['error_count'] === 0;
    }

    /**
     * @param Item $item
     */
    private function isCurrent(array $item, \DateTimeImmutable $now): bool
    {
        return new \DateTimeImmutable($item['startDate']) <= $now
            && (!isset($item['endDate']) || $now <= new \DateTimeImmutable($item['endDate']));
    }

    private function matchesAnyAudience(mixed $audiences): bool
    {
        return $this->isFilledList($audiences) && array_any($audiences, $this->matchesAudience(...));
    }

    private function matchesAudience(mixed $audience): bool
    {
        return \is_array($audience) && $audience !== [] && array_all($audience, $this->matchesFilter(...));
    }

    private function matchesFilter(mixed $value, int|string $filter): bool
    {
        return match ($filter) {
            'shopwareVersion' => $this->matchesVersion($this->shopwareVersion, $value),
            'extensions' => $this->isFilledList($value) && array_any($value, $this->matchesExtension(...)),
            'excludedExtensions' => $this->isFilledList($value)
                && array_all($value, fn (mixed $name): bool => $this->isName($name) && $this->findActiveExtensionVersion($name) === null),
            default => false,
        };
    }

    /**
     * @phpstan-assert-if-true non-empty-list<mixed> $value
     */
    private function isFilledList(mixed $value): bool
    {
        return \is_array($value) && $value !== [] && array_is_list($value);
    }

    private function matchesExtension(mixed $extension): bool
    {
        if (!\is_array($extension) || array_diff(array_keys($extension), ['name', 'constraint']) !== [] || !$this->isName($extension['name'] ?? null)) {
            return false;
        }

        $version = $this->findActiveExtensionVersion($extension['name']);

        return $version !== null
            && (!\array_key_exists('constraint', $extension) || $this->matchesVersion($version, $extension['constraint']));
    }

    private function findActiveExtensionVersion(string $name): ?string
    {
        foreach ($this->pluginInfos as $plugin) {
            if ($plugin['active'] && $plugin['name'] === $name) {
                return $plugin['version'] ?? '';
            }
        }

        foreach ($this->activeAppsLoader->getActiveApps() as $app) {
            if ($app['name'] === $name) {
                return $app['version'];
            }
        }

        return null;
    }

    private function matchesVersion(string $version, mixed $constraint): bool
    {
        try {
            return \is_string($constraint) && Semver::satisfies($version, $constraint);
        } catch (\UnexpectedValueException) {
            return false;
        }
    }
}
