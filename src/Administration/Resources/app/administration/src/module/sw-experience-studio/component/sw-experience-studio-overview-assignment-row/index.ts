import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';
import template from './sw-experience-studio-overview-assignment-row.html.twig';
import './sw-experience-studio-overview-assignment-row.scss';

/**
 * The row of the details of a product or category template that tells how many products or categories are assigned to
 * it. For a merchant who may edit, the button Assignments next to the number opens the assignment in a flyout below
 * the row. After a change, the row emits `changed`, so the Overview shows the current numbers.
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
        /** The number of the assigned products or categories, as the details show it. */
        label: {
            type: String,
            required: true,
        },
        allowEdit: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    emits: ['changed'],

    data() {
        return {
            /** The row while the flyout is open below it. */
            anchorElement: null as HTMLElement | null,
        };
    },

    methods: {
        toggle(): void {
            if (this.anchorElement !== null) {
                this.close();

                return;
            }

            this.anchorElement = this.$el as HTMLElement;
        },

        /** The focus goes back to the button that opened the flyout. */
        close(): void {
            this.anchorElement = null;
            (this.$el as HTMLElement)
                .querySelector<HTMLElement>('.sw-experience-studio-overview-assignment-row__edit')
                ?.focus();
        },

        onChanged(): void {
            this.close();
            this.$emit('changed');
        },
    },
});
