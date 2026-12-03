/**
 * @sw-package fundamentals@discovery
 */
import { flushPromises, mount } from '@vue/test-utils';

type TranslationSource = {
    package: string | null;
    releasePackage: string | null;
    useReleasePackage: boolean;
    enforced: boolean;
    selectable: boolean;
};

const newestSource: TranslationSource = {
    package: null,
    releasePackage: 'v6.7.16.2',
    useReleasePackage: false,
    enforced: false,
    selectable: true,
};

const behindNewestMinorSource: TranslationSource = {
    ...newestSource,
    package: 'v6.7.16.2',
    selectable: false,
};

const releaseSource: TranslationSource = {
    ...newestSource,
    package: 'v6.7.16.2',
    useReleasePackage: true,
};

const updatableLocale = { locale: 'es-ES', name: 'Español', lastUpdate: '2026-01-01', updateAvailable: true };

const slotStub = { template: '<div><slot></slot></div>' };

async function createWrapper(source: TranslationSource, { privileges = ['language.editor'], items = [] as object[] } = {}) {
    const translationService = {
        getList: jest.fn().mockResolvedValue({ total: items.length, items }),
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
                'sw-page': { template: '<div><slot name="smart-bar-actions"></slot><slot name="content"></slot></div>' },
                'sw-card-view': slotStub,
                'sw-button-group': slotStub,
                'sw-context-button': { template: '<div><slot name="button"></slot><slot></slot></div>' },
                'sw-context-menu-item': {
                    props: ['disabled'],
                    emits: ['click'],
                    template: '<button :disabled="disabled" @click="$emit(\'click\')"><slot></slot></button>',
                },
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

function notificationMessages(): string[] {
    const store = Shopware.Store.get('notification');

    return [...Object.values(store.notifications), ...Object.values(store.growlNotifications)]
        .map((notification) => notification.message)
        .filter((message): message is string => typeof message === 'string');
}

describe('module/sw-settings-language/page/sw-settings-language-list translation source', () => {
    /**
     * @characterization
     */
    it('offers no translation source when the installation cannot choose one', async () => {
        const { wrapper } = await createWrapper(behindNewestMinorSource);

        expect(wrapper.find('.sw-settings-language-list__update-snippets-group').exists()).toBe(false);
    });

    /**
     * @characterization
     */
    it('keeps the update button without a dropdown when the installation is behind the newest minor', async () => {
        const { wrapper } = await createWrapper(behindNewestMinorSource, { items: [updatableLocale] });

        expect(wrapper.find('.sw-settings-language-list__button-update-snippets').exists()).toBe(true);
        expect(wrapper.find('.sw-settings-language-list__translation-source').exists()).toBe(false);
    });

    /**
     * @characterization
     */
    it('offers both translation sources without available updates', async () => {
        const { wrapper } = await createWrapper(newestSource);

        const updateButton = wrapper.get<HTMLButtonElement>('.sw-settings-language-list__button-update-snippets');

        expect(updateButton.element.disabled).toBe(true);
        expect(wrapper.get('.sw-settings-language-list__load-newest-translations').text()).toBe(
            'sw-settings-language.list.translationSource.loadNewest',
        );
        expect(wrapper.get('.sw-settings-language-list__load-release-translations').text()).toBe(
            'sw-settings-language.list.translationSource.loadRelease',
        );
    });

    /**
     * @characterization
     */
    it('loads the translations of the installed release', async () => {
        const { wrapper, translationService } = await createWrapper(newestSource);

        await wrapper.get('.sw-settings-language-list__load-release-translations').trigger('click');
        await flushPromises();

        expect(translationService.setSource).toHaveBeenCalledWith(true);
        expect(notificationMessages()).toContain('sw-settings-language.list.translationSource.loadReleaseSuccess');
    });

    /**
     * @characterization
     */
    it('loads the newest translations', async () => {
        const { wrapper, translationService } = await createWrapper(releaseSource);

        await wrapper.get('.sw-settings-language-list__load-newest-translations').trigger('click');
        await flushPromises();

        expect(translationService.setSource).toHaveBeenCalledWith(false);
        expect(notificationMessages()).toContain('sw-settings-language.list.translationSource.loadNewestSuccess');
    });

    /**
     * @characterization
     */
    it('reports translations that could not be loaded', async () => {
        const { wrapper, translationService } = await createWrapper(newestSource);
        translationService.setSource.mockRejectedValue(new Error('failed'));

        await wrapper.get('.sw-settings-language-list__load-release-translations').trigger('click');
        await flushPromises();

        expect(notificationMessages()).toContain('sw-settings-language.list.translationSource.loadError');
    });

    /**
     * @characterization
     */
    it('keeps the update button without a dropdown when the release package is enforced', async () => {
        const { wrapper } = await createWrapper(
            { ...releaseSource, enforced: true, selectable: false },
            { items: [updatableLocale] },
        );

        expect(wrapper.find('.sw-settings-language-list__button-update-snippets').exists()).toBe(true);
        expect(wrapper.find('.sw-settings-language-list__translation-source').exists()).toBe(false);
    });

    /**
     * @characterization
     */
    it('disables the dropdown without the edit privilege', async () => {
        const { wrapper } = await createWrapper(newestSource, { privileges: [] });

        const dropdown = wrapper.get<HTMLButtonElement>('.sw-settings-language-list__button-translation-source');

        expect(dropdown.element.disabled).toBe(true);
    });
});
