/**
 * @sw-package framework
 */

const { Criteria } = Shopware.Data;

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default function createLocaleToLanguageService() {
    return {
        localeToLanguage,
    };

    /**
     * @param {string} locale
     * @return {Promise} languageIdPromise
     */
    function localeToLanguage(locale) {
        const languageRepository = Shopware.Service('repositoryFactory').create('language');
        const criteria = new Criteria(1, 1);

        criteria.addFilter(Criteria.equals('locale.code', locale));
        criteria.setTotalCountMode(0);

        return languageRepository
            .searchIds(criteria, Shopware.Context.api, {
                cacheKey: ['locale-to-language', locale],
                ttl: 5 * 60 * 1000,
            })
            .then(({ data }) => {
                return data[0] ?? Shopware.Context.api.systemLanguageId;
            })
            .catch(() => {
                // Fallback: System default language
                return Shopware.Context.api.systemLanguageId;
            });
    }
}
