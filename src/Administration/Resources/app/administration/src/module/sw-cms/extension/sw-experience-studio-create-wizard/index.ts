import type { CmsService } from 'src/module/sw-cms/service/cms.service';
import template from './sw-experience-studio-create-wizard.html.twig';
import './sw-experience-studio-create-wizard.scss';

const BLANK_TAB = 'blank';
const MIGRATION_TAB = 'cms-migration';

/**
 * The members of the wizard and of this override that the override uses.
 */
type CreateWizard = {
    activeTab: string;
    cmsPageId: string | null;
    isMigrating: boolean;
    isMigrationTab: boolean;
    isCompletable: boolean;
    acl: { can: (privilege: string) => boolean };
    canOpenMigratedLayout: boolean;
    cmsService: CmsService;
    $t: (key: string, values?: Record<string, unknown>) => string;
    migrationErrorMessage: (error: unknown) => string;
    $emit: (event: string, ...args: unknown[]) => void;
    $super: (name: string) => unknown;
    createNotificationError: (notification: { message: string }) => void;
};

/**
 * Adds a tab to the layout creation wizard that starts a layout from an old CMS page. Starting migrates the selected
 * page without saving anything, and the result opens as the new, unsaved layout. Removed together with the old CMS.
 *
 * @private
 * @sw-package discovery
 */
Shopware.Component.override('sw-experience-studio-create-wizard', {
    template,

    inject: {
        cmsService: 'cmsService',
        acl: 'acl',
        // Only the editor opens a migrated, unsaved layout; the Overview saves what the wizard creates.
        canOpenMigratedLayout: { default: false },
    },

    mixins: [Shopware.Mixin.getByName('notification')],

    emits: ['complete'],

    data() {
        return {
            activeTab: BLANK_TAB,
            cmsPageId: null as string | null,
            isMigrating: false,
        };
    },

    computed: {
        creationTabs(this: CreateWizard): Array<{ name: string; label: string; disabled: boolean }> {
            return [
                {
                    name: BLANK_TAB,
                    label: this.$t('sw-cms.extension.sw-experience-studio-create-wizard.blankTab'),
                    disabled: this.isMigrating,
                },
                {
                    name: MIGRATION_TAB,
                    label: this.$t('sw-cms.extension.sw-experience-studio-create-wizard.migrationTab'),
                    disabled: this.isMigrating,
                },
            ];
        },

        canMigrateCmsPages(this: CreateWizard): boolean {
            return this.canOpenMigratedLayout && this.acl.can('cms.viewer');
        },

        isMigrationTab(this: CreateWizard): boolean {
            return this.activeTab === MIGRATION_TAB;
        },

        isCompletable(this: CreateWizard): boolean {
            if (!this.isMigrationTab) {
                return this.$super('isCompletable') === true;
            }

            return this.cmsPageId !== null && !this.isMigrating;
        },
    },

    methods: {
        onCreationTabChange(this: CreateWizard, tab: string): void {
            this.activeTab = tab;
        },

        onCmsPageChange(this: CreateWizard, cmsPageId: string | null): void {
            this.cmsPageId = cmsPageId;
        },

        async onComplete(this: CreateWizard): Promise<void> {
            if (!this.isMigrationTab) {
                this.$super('onComplete');

                return;
            }

            if (!this.isCompletable || this.cmsPageId === null) {
                return;
            }

            this.isMigrating = true;
            try {
                const migration = await this.cmsService.migratePageToContentLayout(this.cmsPageId);

                this.$emit('complete', { name: migration.name, type: migration.rootSource, layout: migration.layout });
            } catch (error) {
                this.createNotificationError({ message: this.migrationErrorMessage(error) });
            } finally {
                this.isMigrating = false;
            }
        },

        /**
         * Names the element without an equivalent when the server reports one, as the tab description announces.
         */
        migrationErrorMessage(this: CreateWizard, error: unknown): string {
            const serverError = (
                error as {
                    response?: {
                        data?: { errors?: Array<{ code?: string; meta?: { parameters?: { elementType?: unknown } } }> };
                    };
                }
            )?.response?.data?.errors?.[0];
            const elementType = serverError?.meta?.parameters?.elementType;

            if (serverError?.code === 'CONTENT__CMS_PAGE_MIGRATION_ELEMENT_NOT_MAPPED' && typeof elementType === 'string') {
                return this.$t('sw-cms.extension.sw-experience-studio-create-wizard.migrationElementNotMapped', {
                    elementType,
                });
            }

            return this.$t('sw-cms.extension.sw-experience-studio-create-wizard.migrationError');
        },
    },
});
