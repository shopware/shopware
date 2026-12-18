import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';
import template from './sw-experience-studio-overview-default-row.html.twig';
import './sw-experience-studio-overview-default-row.scss';

/**
 * The row of the details of a product or category template that tells if it is the default. A template that is not
 * the default for all sales channels gets the button Make default, which asks the merchant to confirm and then makes
 * it the default for all sales channels. The default cannot be removed, only replaced, so the row of the default for
 * all sales channels tells the merchant to make a different template the default. A merchant without the permission sees the button locked, with the reason.
 * The locked button is `aria-disabled` instead of `disabled`, so it stays in the tab order and a screen reader reads
 * the reason with it.
 * After the change, the row emits `changed`, so the Overview shows the current list.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        /** A product template or a category template. */
        item: {
            type: Object as PropType<ContentSystemLayoutOverviewItem>,
            required: true,
        },
        /** Where the template is the default, as the details show it. */
        label: {
            type: String,
            required: true,
        },
        /** Whether the merchant has the editor role and the permission for the system settings. */
        allowChange: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    emits: ['changed'],

    data() {
        return {
            isModalOpen: false,
            lockedReasonId: `sw-experience-studio-overview-default-row-locked-${Shopware.Utils.createId()}`,
        };
    },

    computed: {
        lockedTooltip(): { message: string; disabled: boolean } {
            return {
                message: this.$t('sw-experience-studio.overview.default.locked'),
                disabled: this.allowChange,
            };
        },
    },

    methods: {
        openModal(): void {
            if (this.allowChange) {
                this.isModalOpen = true;
            }
        },

        /** The focus goes back to the button that opened the modal. */
        close(): void {
            this.isModalOpen = false;
            (this.$el as HTMLElement)
                .querySelector<HTMLElement>('.sw-experience-studio-overview-default-row__make-default')
                ?.focus();
        },

        onChanged(): void {
            this.isModalOpen = false;
            this.$emit('changed');
        },
    },
});
