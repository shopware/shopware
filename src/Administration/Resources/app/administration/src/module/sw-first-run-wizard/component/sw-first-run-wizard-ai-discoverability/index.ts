import useNotification from 'src/app/composables/use-notification';
import template from './sw-first-run-wizard-ai-discoverability.html.twig';
import './sw-first-run-wizard-ai-discoverability.scss';

const { Criteria, EntityCollection } = Shopware.Data;

const FILE_FAMILY_AGENTIC = 'agentic';
// Same files and sales channel types as the `sales-channel:file:enable` console command, so UI and CLI installs end alike.
const AGENTIC_FILE_NAMES = ['llms.txt', 'AGENTS.md'];

type MissingFile = {
    salesChannelId: EntityKey<'sales_channel'>;
    fileName: string;
};

type ComponentData = {
    isLoading: boolean;
    isEnabled: boolean;
    salesChannels: Entity<'sales_channel'>[];
};

/**
 * @sw-package discovery
 *
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: ['repositoryFactory'],

    emits: ['loading', 'loaded'],

    data(): ComponentData {
        return {
            isLoading: true,
            isEnabled: true,
            salesChannels: [],
        };
    },

    computed: {
        salesChannelRepository() {
            return this.repositoryFactory.create('sales_channel');
        },

        salesChannelFileRepository() {
            return this.repositoryFactory.create('sales_channel_file');
        },

        salesChannelCriteria() {
            const criteria = new Criteria(1, null);
            criteria.addFilter(
                Criteria.equalsAny('typeId', [
                    Shopware.Defaults.storefrontSalesChannelTypeId,
                    Shopware.Defaults.apiSalesChannelTypeId,
                ]),
            );
            criteria.getAssociation('salesChannelFiles').addFilter(Criteria.equals('fileFamily', FILE_FAMILY_AGENTIC));

            return criteria;
        },

        missingFiles(): MissingFile[] {
            return this.salesChannels.flatMap((salesChannel) => {
                const existingFileNames = (salesChannel.salesChannelFiles ?? []).map((file) => {
                    return file.fileName.toLowerCase();
                });

                return AGENTIC_FILE_NAMES.filter((fileName) => {
                    return !existingFileNames.includes(fileName.toLowerCase());
                }).map((fileName) => {
                    return { salesChannelId: salesChannel.id, fileName };
                });
            });
        },

        // Unlike `sales-channel:file:enable`, the ticked option also switches on files a merchant switched off.
        disabledFiles(): Entity<'sales_channel_file'>[] {
            const agenticFileNames = AGENTIC_FILE_NAMES.map((fileName) => fileName.toLowerCase());

            return this.salesChannels.flatMap((salesChannel) => {
                return (salesChannel.salesChannelFiles ?? []).filter((file) => {
                    return !file.enabled && agenticFileNames.includes(file.fileName.toLowerCase());
                });
            });
        },

        hasSalesChannels(): boolean {
            return this.salesChannels.length > 0;
        },

        isInitialRun(): boolean {
            return Shopware.Store.get('context').app.firstRunWizard === true;
        },

        isActiveInAllSalesChannels(): boolean {
            return this.missingFiles.length === 0 && this.disabledFiles.length === 0;
        },

        description(): string {
            if (this.isInitialRun) {
                return this.$t('sw-first-run-wizard.defaults.aiDiscoverability.description');
            }

            return this.isActiveInAllSalesChannels
                ? this.$t('sw-first-run-wizard.defaults.aiDiscoverability.descriptionActiveInAll')
                : this.$t('sw-first-run-wizard.defaults.aiDiscoverability.descriptionInitialRunOnly');
        },
    },

    created() {
        void this.createdComponent();
    },

    methods: {
        async createdComponent(): Promise<void> {
            await this.loadSalesChannels();
        },

        async loadSalesChannels(): Promise<void> {
            this.isLoading = true;
            this.$emit('loading');

            try {
                const result = await this.salesChannelRepository.search(this.salesChannelCriteria);
                this.salesChannels = Array.from(result);

                if (!this.isInitialRun) {
                    this.isEnabled = this.isActiveInAllSalesChannels;
                }
            } catch {
                this.salesChannels = [];
                useNotification().createNotificationError({
                    message: this.$t('sw-first-run-wizard.defaults.aiDiscoverability.messageLoadError'),
                });
            } finally {
                this.isLoading = false;
                this.$emit('loaded');
            }
        },

        async save(): Promise<void> {
            if (!this.isInitialRun || !this.isEnabled || this.isActiveInAllSalesChannels) {
                return;
            }

            const files = new EntityCollection(
                this.salesChannelFileRepository.route,
                this.salesChannelFileRepository.entityName,
                Shopware.Context.api,
            );

            this.missingFiles.forEach(({ salesChannelId, fileName }) => {
                const file = this.salesChannelFileRepository.create();
                file.salesChannelId = salesChannelId;
                file.fileFamily = FILE_FAMILY_AGENTIC;
                file.fileName = fileName;
                file.enabled = true;

                files.add(file);
            });

            this.disabledFiles.forEach((file) => {
                file.enabled = true;
                files.add(file);
            });

            try {
                await this.salesChannelFileRepository.sync(files);
            } catch (error) {
                // The switched-on flags above live on the loaded entities, so a retry needs them reloaded.
                await this.loadSalesChannels();

                throw error;
            }
        },
    },
});
