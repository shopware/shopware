import useNotification from 'src/app/composables/use-notification';
import type {
    ContentSystemLayoutKeptDefault,
    ContentSystemLayoutOverviewItem,
} from 'src/core/service/api/content-system-layout-overview.api.service';
import { LAYOUT_OVERVIEW_ERROR, getLayoutOverviewErrorCode } from '../../util/layout-overview-error.util';
import template from './sw-experience-studio-overview-default-modal.html.twig';
import './sw-experience-studio-overview-default-modal.scss';

const SNIPPETS = 'sw-experience-studio.overview.defaultModal';

/**
 * Asks the merchant to confirm that a product or category template becomes the default for all sales channels, and
 * makes it the default. Before the merchant confirms, it tells that each product or category without a template of
 * its own changes to the template, without a number, and names each sales channel that keeps its own default.
 *
 * After the change it emits `changed`. When a different user deleted the template in the meantime, it says so and
 * emits `items-changed`, so the Overview shows the current list. Another failure keeps the modal open with the reason,
 * and the default stays as it is.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        /** A product template or a category template that is not the default for all sales channels. */
        item: {
            type: Object as PropType<ContentSystemLayoutOverviewItem>,
            required: true,
        },
    },

    emits: [
        'changed',
        'items-changed',
        'close',
    ],

    data() {
        return {
            keptDefaults: [] as ContentSystemLayoutKeptDefault[],
            isLoading: true,
            hasLoadError: false,
            isSaving: false,
            errorSnippet: null as string | null,
        };
    },

    computed: {
        kindSuffix(): 'Products' | 'Categories' {
            return this.item.kind === 'category' ? 'Categories' : 'Products';
        },

        textSnippet(): string {
            return `${SNIPPETS}.text${this.kindSuffix}`;
        },
    },

    created(): void {
        void this.loadKeptDefaults();
    },

    methods: {
        /** The merchant confirms only after the modal names the sales channels that keep their own default. */
        async loadKeptDefaults(): Promise<void> {
            try {
                this.keptDefaults = await Shopware.Service('contentSystemLayoutOverviewService').getKeptDefaults(
                    this.item.id,
                );
            } catch (error) {
                if (getLayoutOverviewErrorCode(error) === LAYOUT_OVERVIEW_ERROR.layoutNotFound) {
                    this.onItemGone();

                    return;
                }

                this.hasLoadError = true;
                this.errorSnippet = `${SNIPPETS}.loadFailed`;
            } finally {
                this.isLoading = false;
            }
        },

        onModalRootChange(isOpen: boolean): void {
            if (!isOpen) {
                this.onClose();
            }
        },

        onClose(): void {
            if (!this.isSaving) {
                this.$emit('close');
            }
        },

        async makeDefault(): Promise<void> {
            if (this.isLoading || this.hasLoadError || this.isSaving) {
                return;
            }

            this.errorSnippet = null;
            this.isSaving = true;

            try {
                await Shopware.Service('contentSystemLayoutOverviewService').makeDefault(this.item.id);

                useNotification().createNotificationSuccess({
                    message: this.$t(`${SNIPPETS}.changed${this.kindSuffix}`, { name: this.item.name }),
                });
                this.$emit('changed');
            } catch (error) {
                const code = getLayoutOverviewErrorCode(error);

                if (code === LAYOUT_OVERVIEW_ERROR.layoutNotFound) {
                    this.onItemGone();

                    return;
                }

                this.errorSnippet =
                    code === LAYOUT_OVERVIEW_ERROR.missingPrivilege
                        ? 'sw-experience-studio.overview.default.locked'
                        : `${SNIPPETS}.failed`;
            } finally {
                this.isSaving = false;
            }
        },

        /** A different user deleted the template: the Overview shows the current list. */
        onItemGone(): void {
            useNotification().createNotificationWarning({
                message: this.$t('sw-experience-studio.overview.itemMenu.notFound', { name: this.item.name }),
            });
            this.$emit('items-changed');
        },
    },
});
