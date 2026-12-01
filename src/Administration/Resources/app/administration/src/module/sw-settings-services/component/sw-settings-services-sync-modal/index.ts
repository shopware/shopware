import template from './sw-settings-services-sync-modal.html.twig';
import './sw-settings-services-sync-modal.scss';
import extractError from '../../composables/extract-error';

/**
 * @sw-package framework
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    name: 'sw-settings-services-sync-modal',
    template,

    props: {
        asButton: {
            type: Boolean,
            default: false,
        },
    },

    emits: ['sync-started'],

    data() {
        return {
            isLoading: false,
        };
    },

    methods: {
        async syncServices(done: () => void) {
            this.isLoading = true;

            try {
                await Shopware.Service('shopwareServicesService').reconcileServices();

                Shopware.Store.get('notification').createNotification({
                    title: this.$t('sw-settings-services.sync-modal.sync-started-title'),
                    variant: 'positive',
                    message: this.$t('sw-settings-services.sync-modal.sync-started'),
                });

                this.$emit('sync-started');
            } catch (exceptionResponse) {
                Shopware.Store.get('notification').createNotification({
                    title: this.$t('global.default.error'),
                    variant: 'critical',
                    message: extractError(exceptionResponse),
                    autoClose: false,
                });
            } finally {
                this.isLoading = false;
            }

            done();
        },
    },
});
