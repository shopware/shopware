/**
 * @sw-package fundamentals@discovery
 */
import { flushPromises, mount } from '@vue/test-utils';

type TranslationSource = {
    package: string | null;
    releasePackage: string | null;
    useReleasePackage: boolean;
    enforced: boolean;
};

const newestSource: TranslationSource = {
    package: null,
    releasePackage: 'v6.7.16.2',
    useReleasePackage: false,
    enforced: false,
};

const releaseSource: TranslationSource = {
    ...newestSource,
    package: 'v6.7.16.2',
    useReleasePackage: true,
};

const slotStub = { template: '<div><slot></slot></div>' };

async function createWrapper(source: TranslationSource, privileges = ['language.editor']) {
    const translationService = {
        getList: jest.fn().mockResolvedValue({ total: 0, items: [] }),
        getMeta: jest.fn().mockResolvedValue({ builtInLocales: ['de-DE', 'en-GB'], source }),
        setSource: jest.fn().mockResolvedValue({ updated: [], skipped: [], unavailable: [] }),
    };

    const wrapper = mount(await wrapTestComponent('sw-settings-language-list', { sync: true }), {
        global: {
            mocks: {
                $route: { params: {}, query: { page: 1, limit: 25 } },
                $router: { push: jest.fn() },
            },
            provide: {
                repositoryFactory: {
                    create: () => ({ search: () => Promise.resolve([]) }),
                },
                translationService,
                acl: { can: (privilege: string) => privileges.includes(privilege) },
                searchRankingService: { isValidTerm: () => false },
            },
            stubs: {
                'sw-page': { template: '<div><slot name="content"></slot></div>' },
                'sw-card-view': slotStub,
                'sw-entity-listing': true,
                'sw-settings-language-add-modal': true,
                'sw-modal': true,
                'router-link': true,
            },
        },
    });

    await flushPromises();

    return { wrapper, translationService };
}

describe('module/sw-settings-language/page/sw-settings-language-list translation source', () => {
    /**
     * @characterization
     */
    it('offers no snippet version when the installed version has no release package', async () => {
        const { wrapper } = await createWrapper({ ...newestSource, releasePackage: null });

        expect(wrapper.find('.sw-settings-language-list__translation-source').exists()).toBe(false);
    });

    /**
     * @characterization
     */
    it('describes that the newest snippets are used', async () => {
        const { wrapper } = await createWrapper(newestSource);

        const card = wrapper.get('.sw-settings-language-list__translation-source');
        const input = card.get<HTMLInputElement>('input[type="checkbox"]');

        expect(card.text()).toContain('sw-settings-language.list.translationSource.currentNewest');
        expect(input.element.checked).toBe(false);
        expect(input.element.disabled).toBe(false);
    });

    /**
     * @characterization
     */
    it('describes the package the snippets are read from', async () => {
        const { wrapper } = await createWrapper(releaseSource);

        const card = wrapper.get('.sw-settings-language-list__translation-source');

        expect(card.text()).toContain('sw-settings-language.list.translationSource.currentPackage');
        expect(card.get<HTMLInputElement>('input[type="checkbox"]').element.checked).toBe(true);
    });

    /**
     * @characterization
     */
    it('switches to the release package and shows the new source', async () => {
        const { wrapper, translationService } = await createWrapper(newestSource);
        translationService.getMeta.mockResolvedValue({ builtInLocales: [], source: releaseSource });

        await wrapper.get('.sw-settings-language-list__translation-source input[type="checkbox"]').setValue(true);
        await flushPromises();

        expect(translationService.setSource).toHaveBeenCalledWith(true);
        expect(wrapper.get('.sw-settings-language-list__translation-source').text()).toContain(
            'sw-settings-language.list.translationSource.currentPackage',
        );
    });

    /**
     * @characterization
     */
    it('keeps the previous source when the switch fails', async () => {
        const { wrapper, translationService } = await createWrapper(newestSource);
        translationService.setSource.mockRejectedValue(new Error('failed'));

        await wrapper.get('.sw-settings-language-list__translation-source input[type="checkbox"]').setValue(true);
        await flushPromises();

        const messages = Object.values(Shopware.Store.get('notification').notifications).map(
            (notification) => notification.message,
        );

        expect(messages).toContain('sw-settings-language.list.translationSource.switchError');
        expect(wrapper.get('.sw-settings-language-list__translation-source').text()).toContain(
            'sw-settings-language.list.translationSource.currentNewest',
        );
    });

    /**
     * @characterization
     */
    it.each([
        ['without the edit privilege', newestSource, []],
        ['when the release package is enforced', { ...releaseSource, enforced: true }, ['language.editor']],
    ])('disables the switch %s', async (_, source, privileges) => {
        const { wrapper } = await createWrapper(source, privileges);

        const input = wrapper.get<HTMLInputElement>('.sw-settings-language-list__translation-source input[type="checkbox"]');

        expect(input.element.disabled).toBe(true);
    });
});
