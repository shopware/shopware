import useNotification from 'src/app/composables/use-notification';
import template from './sw-first-run-wizard-ai-discoverability.html.twig';
import './sw-first-run-wizard-ai-discoverability.scss';

const { Criteria } = Shopware.Data;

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

        hasSalesChannels(): boolean {
            return this.salesChannels.length > 0;
        },
    },

    created() {
        this.$emit('loading');
        void this.createdComponent();
    },

    methods: {
        async createdComponent(): Promise<void> {
            await this.loadSalesChannels();
        },

        async loadSalesChannels(): Promise<void> {
            this.isLoading = true;

            try {
                const result = await this.salesChannelRepository.search(this.salesChannelCriteria);
                this.salesChannels = Array.from(result);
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
            if (!this.isEnabled || this.missingFiles.length === 0) {
                return;
            }

            try {
                await Promise.all(
                    this.missingFiles.map(({ salesChannelId, fileName }) => {
                        const file = this.salesChannelFileRepository.create();
                        file.salesChannelId = salesChannelId;
                        file.fileFamily = FILE_FAMILY_AGENTIC;
                        file.fileName = fileName;
                        file.enabled = true;

                        return this.salesChannelFileRepository.save(file);
                    }),
                );
            } finally {
                // A retry after a partial failure must only create the files that are still missing.
                await this.loadSalesChannels();
            }
        },
    },
});
