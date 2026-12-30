<?php declare(strict_types=1);

namespace Shopware\Core\System\Language;

use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\Locale\LocaleCollection;
use Shopware\Core\System\Locale\LocaleEntity;

/**
 * @extends EntityCollection<LanguageEntity>
 *
 * @codeCoverageIgnore
 */
#[Package('fundamentals@discovery')]
class LanguageCollection extends EntityCollection
{
    /**
     * @return array<string>
     */
    public function getParentIds(): array
    {
        return $this->fmap(static fn (LanguageEntity $language): ?string => $language->getParentId());
    }

    public function filterByParentId(string $id): LanguageCollection
    {
        return $this->filter(static fn (LanguageEntity $language): bool => $language->getParentId() === $id);
    }

    /**
     * @return array<string>
     */
    public function getLocaleIds(): array
    {
        return $this->fmap(static fn (LanguageEntity $language): string => $language->getLocaleId());
    }

    public function filterByLocaleId(string $id): LanguageCollection
    {
        return $this->filter(static fn (LanguageEntity $language): bool => $language->getLocaleId() === $id);
    }

    public function getLocales(): LocaleCollection
    {
        return new LocaleCollection(
            $this->fmap(static fn (LanguageEntity $language): ?LocaleEntity => $language->getLocale())
        );
    }

    public function getApiAlias(): string
    {
        return 'language_collection';
    }

    protected function getExpectedClass(): string
    {
        return LanguageEntity::class;
    }
}
