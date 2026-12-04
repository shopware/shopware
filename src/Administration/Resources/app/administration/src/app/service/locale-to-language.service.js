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
        const apiContext = Shopware.Context.api;
        const repoFactory = Shopware.Service('repositoryFactory');
        const localeRepo = repoFactory.create('locale', '/locale');
        const localeCriteria = new Criteria(1, 25);

        localeCriteria.addFilter(Criteria.equals('code', locale)).addAssociation('languages');

        return localeRepo
            .search(localeCriteria, apiContext, {
                cacheKey: ['locale-to-language', locale],
                ttl: 5 * 60 * 1000,
            })
            .then((data) => {
                return data.first().languages.first().id;
            })
            .catch(() => {
                // Fallback: System default language
                return Shopware.Context.api.systemLanguageId;
            });
    }
}
