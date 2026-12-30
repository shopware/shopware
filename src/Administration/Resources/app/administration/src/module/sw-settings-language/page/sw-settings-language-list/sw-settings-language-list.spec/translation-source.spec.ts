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

const fixedSource: TranslationSource = {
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

// Like the real menu item, a disabled one still passes its click on
const clickableMenuItemStub = {
    emits: ['click'],
    template: '<div @click="$emit(\'click\')"><slot></slot></div>',
};

async function createWrapper(
    source: TranslationSource,
    {
        privileges = ['language.editor'],
        items = [] as object[],
        stubs = {} as Record<string, unknown>,
        mocks = {} as Record<string, unknown>,
    } = {},
) {
    const translationService = {
        getList: jest.fn().mockResolvedValue({ total: items.length, items }),
        getMeta: jest.fn().mockResolvedValue({ builtInLocales: ['de-DE', 'en-GB'], source }),
        setSource: jest.fn().mockResolvedValue({ updated: [], skipped: [], unavailable: [] }),
        install: jest.fn().mockResolvedValue({}),
    };

    const wrapper = mount(await wrapTestComponent('sw-settings-language-list', { sync: true }), {
        global: {
            mocks: {
                $route: { params: {}, query: { page: 1, limit: 25 } },
                $router: { push: jest.fn() },
                ...mocks,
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
                ...stubs,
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
        const { wrapper } = await createWrapper(fixedSource);

        expect(wrapper.find('.sw-settings-language-list__button-update-snippets').exists()).toBe(false);
        expect(wrapper.find('.sw-settings-language-list__translation-source').exists()).toBe(false);
    });

    /**
     * @characterization
     */
    it('keeps the update button without a dropdown when the installation cannot choose its translation source', async () => {
        const { wrapper } = await createWrapper(fixedSource, { items: [updatableLocale] });

        expect(wrapper.find('.sw-settings-language-list__button-update-snippets').exists()).toBe(true);
        expect(wrapper.find('.sw-settings-language-list__translation-source').exists()).toBe(false);
    });

    /**
     * @characterization
     */
    it('offers both translation sources without available updates', async () => {
        const { wrapper } = await createWrapper(newestSource);

        expect(wrapper.find('.sw-settings-language-list__button-update-snippets').exists()).toBe(false);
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
        translationService.getMeta.mockResolvedValue({ builtInLocales: [], source: releaseSource });

        await wrapper.get('.sw-settings-language-list__load-release-translations').trigger('click');
        await flushPromises();

        expect(translationService.setSource).toHaveBeenCalledWith(true);
        expect(notificationMessages()).toContain('sw-settings-language.list.translationSource.loadReleaseSuccess');
    });

    /**
     * The success message named the release package, although the package of an older release was read.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23648#discussion_r4868476989
     */
    describe('unpublished release package', () => {
        /** @regression */
        it('names the package that was read instead', async () => {
            const { wrapper, translationService } = await createWrapper(newestSource, {
                mocks: { $t: (key: string, params?: { version?: string }) => [key, params?.version].join(' ') },
            });
            translationService.getMeta.mockResolvedValue({
                builtInLocales: [],
                source: { ...releaseSource, package: 'v6.7.15.0' },
            });

            await wrapper.get('.sw-settings-language-list__load-release-translations').trigger('click');
            await flushPromises();

            expect(notificationMessages()).toContain(
                'sw-settings-language.list.translationSource.loadReleaseSuccess v6.7.15.0',
            );
        });

        /** @regression */
        it('reports the newest translations when no package was read', async () => {
            const { wrapper, translationService } = await createWrapper(newestSource);
            translationService.getMeta.mockResolvedValue({
                builtInLocales: [],
                source: { ...releaseSource, package: null },
            });

            await wrapper.get('.sw-settings-language-list__load-release-translations').trigger('click');
            await flushPromises();

            expect(notificationMessages()).toContain('sw-settings-language.list.translationSource.loadNewestSuccess');
        });
    });

    /**
     * A snippet update started while the source was switched, so two installs wrote the same locale.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23648#discussion_r4868471314
     */
    describe('snippet updates while the source is switched', () => {
        const listingStub = {
            template: `<div>
                <slot name="more-actions" :item="{ locale: { code: 'es-ES' } }"></slot>
                <slot name="bulk-additional"></slot>
            </div>`,
        };

        /** @regression */
        it('disables the update of a language and hides the update of the selection', async () => {
            const { wrapper, translationService } = await createWrapper(newestSource, {
                items: [updatableLocale],
                stubs: { 'sw-entity-listing': listingStub },
            });
            translationService.setSource.mockReturnValue(new Promise(() => {}));
            await wrapper.setData({ snippetSelection: { id: { locale: { code: 'es-ES' } } } });

            expect(wrapper.find('.sw-settings-language-list__bulk-update-snippets').exists()).toBe(true);

            await wrapper.get('.sw-settings-language-list__load-release-translations').trigger('click');
            await flushPromises();

            const rowAction = wrapper.get<HTMLButtonElement>('.sw-settings-language-list__update-snippets-action');

            expect(rowAction.element.disabled).toBe(true);
            expect(wrapper.find('.sw-settings-language-list__bulk-update-snippets').exists()).toBe(false);
        });

        /** @regression */
        it('does not update the snippets of a language', async () => {
            const { wrapper, translationService } = await createWrapper(newestSource, {
                items: [updatableLocale],
                stubs: { 'sw-entity-listing': listingStub, 'sw-context-menu-item': clickableMenuItemStub },
            });
            translationService.setSource.mockReturnValue(new Promise(() => {}));

            await wrapper.get('.sw-settings-language-list__load-release-translations').trigger('click');
            await wrapper.get('.sw-settings-language-list__update-snippets-action').trigger('click');
            await flushPromises();

            expect(translationService.install).not.toHaveBeenCalled();
        });
    });

    /**
     * The label sat on the inner button, so the focused button was announced as "Open context menu".
     * @regression
     * @see https://github.com/shopware/shopware/pull/23648#discussion_r4868482974
     */
    it('labels the button that opens the menu', async () => {
        const { wrapper } = await createWrapper(newestSource, {
            stubs: { 'sw-context-button': await wrapTestComponent('sw-context-button', { sync: true }) },
        });

        expect(wrapper.get('.sw-settings-language-list__translation-source').attributes('aria-label')).toBe(
            'sw-settings-language.list.translationSource.buttonLabel',
        );
    });

    /**
     * @characterization
     */
    it('loads the newest translations', async () => {
        const { wrapper, translationService } = await createWrapper(releaseSource);
        translationService.getMeta.mockResolvedValue({ builtInLocales: [], source: newestSource });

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

    /**
     * The dropdown was only disabled on its inner button, so the menu still opened and switched the source.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23648#discussion_r4822061807
     */
    describe('disabled dropdown', () => {
        /** @regression */
        it('does not open the menu without the edit privilege', async () => {
            const { wrapper } = await createWrapper(newestSource, {
                privileges: [],
                stubs: { 'sw-context-button': await wrapTestComponent('sw-context-button', { sync: true }) },
            });

            const dropdown = wrapper.get('.sw-settings-language-list__translation-source');
            await dropdown.trigger('click');
            await dropdown.trigger('keydown.enter');

            expect(dropdown.classes()).toContain('is--disabled');
            expect(wrapper.find('.sw-settings-language-list__load-newest-translations').exists()).toBe(false);
        });

        /** @regression */
        it('does not switch the source without the edit privilege', async () => {
            const { wrapper, translationService } = await createWrapper(releaseSource, {
                privileges: [],
                stubs: { 'sw-context-menu-item': clickableMenuItemStub },
            });

            await wrapper.get('.sw-settings-language-list__load-newest-translations').trigger('click');
            await flushPromises();

            expect(translationService.setSource).not.toHaveBeenCalled();
        });

        /** @regression */
        it('does not switch the source while snippets are updating', async () => {
            const { wrapper, translationService } = await createWrapper(newestSource, {
                stubs: { 'sw-context-menu-item': clickableMenuItemStub },
            });
            await wrapper.setData({ updatingLocales: ['es-ES'] });

            await wrapper.get('.sw-settings-language-list__load-release-translations').trigger('click');
            await flushPromises();

            expect(translationService.setSource).not.toHaveBeenCalled();
        });
    });

    /**
     * @characterization
     */
    it('disables the source the installation already reads', async () => {
        const { wrapper } = await createWrapper(releaseSource);

        const newest = wrapper.get<HTMLButtonElement>('.sw-settings-language-list__load-newest-translations');
        const release = wrapper.get<HTMLButtonElement>('.sw-settings-language-list__load-release-translations');

        expect(newest.element.disabled).toBe(false);
        expect(release.element.disabled).toBe(true);
    });

    /**
     * @characterization
     */
    it('does not load the source the installation already reads again', async () => {
        const { wrapper, translationService } = await createWrapper(releaseSource, {
            stubs: { 'sw-context-menu-item': clickableMenuItemStub },
        });

        await wrapper.get('.sw-settings-language-list__load-release-translations').trigger('click');
        await flushPromises();

        expect(translationService.setSource).not.toHaveBeenCalled();
    });
});
