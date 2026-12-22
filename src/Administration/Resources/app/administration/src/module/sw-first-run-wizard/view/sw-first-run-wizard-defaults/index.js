import useNotification from 'src/app/composables/use-notification';
import template from './sw-first-run-wizard-defaults.html.twig';
import './sw-first-run-wizard-defaults.scss';

/**
 * @sw-package fundamentals@after-sales
 *
 * @private
 */
export default {
    template,

    inject: ['repositoryFactory'],

    emits: ['frw-set-title', 'frw-redirect', 'buttons-update'],

    data() {
        return {
            isLoading: false,
            defaultSalesChannelCardLoaded: false,
            aiDiscoverabilityLoading: false,
            salesChannel: null,
            configData: {
                null: {
                    'core.defaultSalesChannel.salesChannel': [],
                    'core.defaultSalesChannel.active': true,
                    'core.defaultSalesChannel.visibility': {},
                },
            },
        };
    },

    computed: {
        salesChannelRepository() {
            return this.repositoryFactory.create('sales_channel');
        },

        buttonConfig() {
            const buttons = [
                {
                    key: 'next',
                    label: this.$t('sw-first-run-wizard.general.buttonNext'),
                    position: 'right',
                    variant: 'primary',
                    action: this.nextAction.bind(this),
                    disabled: !this.defaultSalesChannelCardLoaded || this.aiDiscoverabilityLoading || this.isLoading,
                },
            ];

            if (!Shopware.Store.get('context').app.config.settings?.disableExtensionManagement) {
                buttons.unshift({
                    key: 'back',
                    label: this.$t('global.default.back'),
                    position: 'left',
                    variant: 'secondary',
                    action: 'sw.first.run.wizard.index.data-import',
                    disabled: false,
                });
            }

            return buttons;
        },
    },

    watch: {
        buttonConfig: {
            handler() {
                this.updateButtons();
            },
            deep: true,
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent() {
            this.updateButtons();
            this.setTitle();
        },

        setTitle() {
            this.$emit('frw-set-title', this.$t('sw-first-run-wizard.defaults.modalTitle'));
        },

        async nextAction() {
            this.isLoading = true;

            try {
                await this.$refs.defaultSalesChannelCard.saveSalesChannelVisibilityConfig();
                await this.$refs.aiDiscoverability?.save();
            } catch {
                useNotification().createNotificationError({
                    message: this.$t('sw-first-run-wizard.defaults.messageSaveError'),
                });

                return;
            } finally {
                this.isLoading = false;
            }

            this.$emit('frw-redirect', 'sw.first.run.wizard.index.mailer.selection');
        },

        updateButtons() {
            this.$emit('buttons-update', this.buttonConfig);
        },

        updateSalesChannel(salesChannel) {
            this.salesChannel = salesChannel;
        },
    },
};
