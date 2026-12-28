/**
 * @sw-package framework
 */
import createLocaleToLanguageService from './locale-to-language.service';

describe('src/app/service/locale-to-language.service', () => {
    let searchIds;
    let create;

    beforeEach(() => {
        searchIds = jest.fn(async () => ({ total: 1, data: ['german-language-id'] }));
        create = jest.spyOn(Shopware.Service('repositoryFactory'), 'create').mockReturnValue({ searchIds });
    });

    it('should return the id of the first language of the locale', async () => {
        const languageId = await createLocaleToLanguageService().localeToLanguage('de-DE');

        expect(languageId).toBe('german-language-id');
        expect(create).toHaveBeenCalledWith('language');

        const [criteria] = searchIds.mock.calls[0];
        expect(criteria.limit).toBe(1);
        expect(criteria.filters).toEqual([
            {
                type: 'equals',
                field: 'locale.code',
                value: 'de-DE',
            },
        ]);
    });

    it('should share the lookup of the same locale code', async () => {
        const service = createLocaleToLanguageService();

        await service.localeToLanguage('de-DE');
        await service.localeToLanguage('de-DE');
        await service.localeToLanguage('en-GB');

        const [german, germanAgain, english] = searchIds.mock.calls.map(([, , cacheOptions]) => cacheOptions);

        expect(german).toEqual({ cacheKey: ['locale-to-language', 'de-DE'], ttl: expect.any(Number) });
        expect(germanAgain.cacheKey).toEqual(german.cacheKey);
        expect(english.cacheKey).not.toEqual(german.cacheKey);
    });

    it('should fall back to the system language when no language uses the locale', async () => {
        searchIds.mockResolvedValueOnce({ total: 0, data: [] });

        const languageId = await createLocaleToLanguageService().localeToLanguage('de-DE');

        expect(languageId).toBe(Shopware.Context.api.systemLanguageId);
    });

    it('should fall back to the system language when the lookup fails', async () => {
        searchIds.mockRejectedValueOnce(new Error('Network error'));

        const languageId = await createLocaleToLanguageService().localeToLanguage('de-DE');

        expect(languageId).toBe(Shopware.Context.api.systemLanguageId);
    });
});
