/**
 * @sw-package discovery
 */
import type { CmsPageMigration } from 'src/module/sw-cms/service/cms.service';

type Config = {
    computed: Record<string, (this: unknown) => unknown>;
    methods: Record<string, (this: unknown, ...args: unknown[]) => unknown>;
};

async function loadOverride(): Promise<Config> {
    const override = jest.spyOn(Shopware.Component, 'override');
    await import('./index');

    return override.mock.calls.find(
        ([componentName]) => componentName === 'sw-experience-studio-create-wizard',
    )?.[1] as unknown as Config;
}

let config: Config;

function createWizard(overrides: Record<string, unknown> = {}) {
    return {
        isMigrationTab: true,
        cmsPageId: 'page-1',
        isMigrating: false,
        isCompletable: true,
        cmsService: { migratePageToContentLayout: jest.fn<Promise<CmsPageMigration>, [string]>() },
        $t: (key: string, values?: Record<string, unknown>) => (values ? `${key} ${JSON.stringify(values)}` : key),
        $emit: jest.fn(),
        $super: jest.fn(),
        createNotificationError: jest.fn(),
        migrationErrorMessage(error: unknown): string {
            return config.methods.migrationErrorMessage.call(this, error) as string;
        },
        ...overrides,
    };
}

describe('module/sw-cms/extension/sw-experience-studio-create-wizard', () => {
    beforeAll(async () => {
        config = await loadOverride();
    });

    /** @characterization */
    it('offers the CMS page tab only to users who may read CMS pages', () => {
        expect(config.computed.canMigrateCmsPages.call({ canOpenMigratedLayout: true, acl: { can: () => true } })).toBe(
            true,
        );
        expect(config.computed.canMigrateCmsPages.call({ canOpenMigratedLayout: true, acl: { can: () => false } })).toBe(
            false,
        );
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/pull/24349#discussion_r4976941298
     */
    it('offers the CMS page tab only where the migrated layout can be opened', () => {
        expect(config.computed.canMigrateCmsPages.call({ canOpenMigratedLayout: false, acl: { can: () => true } })).toBe(
            false,
        );
    });

    /** @characterization */
    it('disables both tabs while a page is migrated', () => {
        const tabs = config.computed.creationTabs.call(createWizard({ isMigrating: true })) as Array<{ disabled: boolean }>;

        expect(tabs.map((tab) => tab.disabled)).toEqual([true, true]);
    });

    /** @characterization */
    it('completes the blank tab as the wizard does, and the CMS page tab once a page is selected', () => {
        const blank = createWizard({ isMigrationTab: false, $super: jest.fn().mockReturnValue(true) });
        expect(config.computed.isCompletable.call(blank)).toBe(true);
        expect(blank.$super).toHaveBeenCalledWith('isCompletable');

        expect(config.computed.isCompletable.call(createWizard())).toBe(true);
        expect(config.computed.isCompletable.call(createWizard({ cmsPageId: null }))).toBe(false);
        expect(config.computed.isCompletable.call(createWizard({ isMigrating: true }))).toBe(false);
    });

    /** @characterization */
    it('only remembers the selected page', () => {
        const wizard = createWizard({ cmsPageId: null });

        config.methods.onCmsPageChange.call(wizard, 'page-2');

        expect(wizard.cmsPageId).toBe('page-2');
        expect(wizard.cmsService.migratePageToContentLayout).not.toHaveBeenCalled();
        expect(wizard.$emit).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('migrates the page on start and completes with its name, type and layout', async () => {
        const layout = [{ id: 'a', component: 'Sw:Grid:Container' }];
        const wizard = createWizard();
        wizard.cmsService.migratePageToContentLayout.mockResolvedValue({
            name: 'Listing (2)',
            rootSource: 'category',
            layout,
        });

        await config.methods.onComplete.call(wizard);

        expect(wizard.cmsService.migratePageToContentLayout).toHaveBeenCalledWith('page-1');
        expect(wizard.$emit).toHaveBeenCalledWith('complete', { name: 'Listing (2)', type: 'category', layout });
        expect(wizard.isMigrating).toBe(false);
    });

    /** @characterization */
    it('shows an error notification and stays open when the migration fails', async () => {
        const wizard = createWizard();
        wizard.cmsService.migratePageToContentLayout.mockRejectedValue(new Error('Not found'));

        await config.methods.onComplete.call(wizard);

        expect(wizard.createNotificationError).toHaveBeenCalledWith({
            message: 'sw-cms.extension.sw-experience-studio-create-wizard.migrationError',
        });
        expect(wizard.$emit).not.toHaveBeenCalled();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/pull/24349#discussion_r4976968587
     */
    it('names the element without an equivalent that fails the migration', async () => {
        const wizard = createWizard();
        wizard.cmsService.migratePageToContentLayout.mockRejectedValue({
            response: {
                data: {
                    errors: [
                        {
                            code: 'CONTENT__CMS_PAGE_MIGRATION_ELEMENT_NOT_MAPPED',
                            meta: { parameters: { elementType: 'form' } },
                        },
                    ],
                },
            },
        });

        await config.methods.onComplete.call(wizard);

        expect(wizard.createNotificationError).toHaveBeenCalledWith({
            message: 'sw-cms.extension.sw-experience-studio-create-wizard.migrationElementNotMapped {"elementType":"form"}',
        });
    });

    /** @characterization */
    it('completes the blank tab as the wizard does', async () => {
        const wizard = createWizard({ isMigrationTab: false });

        await config.methods.onComplete.call(wizard);

        expect(wizard.$super).toHaveBeenCalledWith('onComplete');
        expect(wizard.cmsService.migratePageToContentLayout).not.toHaveBeenCalled();
    });
});
