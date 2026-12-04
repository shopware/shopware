/**
 * @sw-package framework
 */
import createLocaleToLanguageService from './locale-to-language.service';

describe('src/app/service/locale-to-language.service', () => {
    let search;

    beforeEach(() => {
        search = jest.fn(async () => ({
            first: () => ({
                languages: { first: () => ({ id: 'german-language-id' }) },
            }),
        }));

        jest.spyOn(Shopware.Service('repositoryFactory'), 'create').mockReturnValue({ search });
    });

    it('should return the id of the first language of the locale', async () => {
        const languageId = await createLocaleToLanguageService().localeToLanguage('de-DE');

        expect(languageId).toBe('german-language-id');
        expect(search.mock.calls[0][0].filters).toEqual([
            {
                type: 'equals',
                field: 'code',
                value: 'de-DE',
            },
        ]);
    });

    it('should share the lookup of the same locale code', async () => {
        const service = createLocaleToLanguageService();

        await service.localeToLanguage('de-DE');
        await service.localeToLanguage('de-DE');
        await service.localeToLanguage('en-GB');

        const [german, germanAgain, english] = search.mock.calls.map(([, , cacheOptions]) => cacheOptions);

        expect(german).toEqual({ cacheKey: ['locale-to-language', 'de-DE'], ttl: expect.any(Number) });
        expect(germanAgain.cacheKey).toEqual(german.cacheKey);
        expect(english.cacheKey).not.toEqual(german.cacheKey);
    });

    it('should fall back to the system language when the lookup fails', async () => {
        search.mockRejectedValueOnce(new Error('Network error'));

        const languageId = await createLocaleToLanguageService().localeToLanguage('de-DE');

        expect(languageId).toBe(Shopware.Context.api.systemLanguageId);
    });
});
