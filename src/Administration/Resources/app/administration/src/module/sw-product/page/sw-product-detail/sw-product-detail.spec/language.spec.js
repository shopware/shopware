/**
 * @sw-package inventory
 */

import { deprecations } from 'test/_helper_/deprecations';
import { createWrapper, registerCmsPageStoreStub, setupProductDetailPage, silenceBaselinedPageDeprecations } from './setup';

describe('module/sw-product/page/sw-product-detail', () => {
    let wrapper;

    let restoreConsoleError;

    beforeAll(() => {
        restoreConsoleError = silenceBaselinedPageDeprecations();
        registerCmsPageStoreStub();
    });

    async function expectLanguageLoadOnChange(loadsLanguage) {
        wrapper.unmount();
        const getFunction = jest.fn((id) => Promise.resolve({ id, variation: [] }));
        wrapper = await createWrapper(undefined, getFunction);
        await flushPromises();
        const api = Shopware.Store.get('context').api;
        const originalLanguageId = api.languageId;
        const originalLanguage = api.language;
        getFunction.mockClear();

        try {
            wrapper.getComponent('sw-language-switch-stub').vm.$emit('on-change', 'german');
            await flushPromises();

            expect(api.languageId).toBe('german');
            expect(getFunction.mock.calls.map(([id]) => id).includes('german')).toBe(loadsLanguage);
        } finally {
            api.languageId = originalLanguageId;
            api.language = originalLanguage;
        }
    }

    beforeEach(async () => {
        wrapper = await setupProductDetailPage();
    });

    afterEach(() => {
        if (wrapper) {
            wrapper.unmount();
        }
    });

    afterAll(() => {
        restoreConsoleError();
    });

    // @deprecated tag:v6.8.0 - Test will be removed together with `loadLanguage()` and `languageCriteria`.
    it.deprecated('v6.8.0.0')('still loads the content language when the language changes', async () => {
        await expectLanguageLoadOnChange(true);
    });

    it.activeFeatureFlags(['v6.8.0.0'])(
        'leaves loading the content language to the language service when the language changes',
        async () => {
            await expectLanguageLoadOnChange(false);
        },
    );

    // @deprecated tag:v6.8.0 - Test will be removed together with `loadLanguage()` and `languageCriteria`.
    it.deprecated('v6.8.0.0')(
        'keeps the deprecated loadLanguage setting the content language until the 6.8 major',
        async () => {
            wrapper.unmount();
            wrapper = await createWrapper(undefined, (id) => Promise.resolve({ id, variation: [] }));
            await flushPromises();
            const api = Shopware.Store.get('context').api;
            const originalLanguageId = api.languageId;
            const originalLanguage = api.language;

            try {
                api.languageId = 'german';
                // eslint-disable-next-line sw-test-rules/no-vm-access -- extensions may still call the deprecated loadLanguage()
                await wrapper.vm.loadLanguage('german');

                expect(api.language).toEqual(expect.objectContaining({ id: 'german' }));
                expect(deprecations).toHaveTriggered('sw-product-detail.loadLanguage() is deprecated');
                expect(deprecations).toHaveTriggered('sw-product-detail.languageCriteria is deprecated');
            } finally {
                api.languageId = originalLanguageId;
                api.language = originalLanguage;
            }
        },
    );

    // @deprecated tag:v6.8.0 - Test will be removed together with `loadLanguage()` and `languageCriteria`.
    it.deprecated('v6.8.0.0')(
        'keeps the content language when the deprecated loadLanguage resolves after another switch',
        async () => {
            wrapper.unmount();
            wrapper = await createWrapper(undefined, (id) => Promise.resolve({ id, variation: [] }));
            await flushPromises();
            const api = Shopware.Store.get('context').api;
            const originalLanguage = api.language;

            try {
                // eslint-disable-next-line sw-test-rules/no-vm-access -- extensions may still call the deprecated loadLanguage()
                await wrapper.vm.loadLanguage('german');

                expect(api.language).toBe(originalLanguage);
                expect(deprecations).toHaveTriggered('sw-product-detail.loadLanguage() is deprecated');
                expect(deprecations).toHaveTriggered('sw-product-detail.languageCriteria is deprecated');
            } finally {
                api.language = originalLanguage;
            }
        },
    );

    // @deprecated tag:v6.8.0 - Test will be removed together with `loadLanguage()` and `languageCriteria`.
    it.deprecated('v6.8.0.0')('keeps the deprecated languageCriteria loading the locale until the 6.8 major', async () => {
        // eslint-disable-next-line sw-test-rules/no-vm-access -- languageCriteria is deprecated and no longer used by the page
        const criteria = wrapper.vm.languageCriteria;

        expect(criteria.getAssociation('locale')).toBeDefined();
        expect(criteria.totalCountMode).toBe(0);
        expect(deprecations).toHaveTriggered('sw-product-detail.languageCriteria is deprecated');
    });
});
