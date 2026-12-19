import template from './sw-experience-studio-overview-confirm-delete-modal.html.twig';
import './sw-experience-studio-overview-confirm-delete-modal.scss';

/**
 * Asks to confirm the delete of a saved view or a workspace of the left panel of the Overview, and deletes it with
 * `remove`. While it deletes, it cannot be closed. When the delete fails, it stays open and tells so, and the merchant
 * can try again or cancel. After the delete it emits `deleted`.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        title: {
            type: String,
            required: true,
        },
        text: {
            type: String,
            required: true,
        },
        /** What the modal tells after a failed delete. */
        failedText: {
            type: String,
            required: true,
        },
        /** Deletes what the modal asks about. */
        remove: {
            type: Function as PropType<() => Promise<unknown>>,
            required: true,
        },
    },

    emits: {
        deleted: () => true,
        close: () => true,
    },

    data() {
        return {
            isDeleting: false,
            hasError: false,
        };
    },

    methods: {
        onModalChange(isOpen: boolean): void {
            if (!isOpen && !this.isDeleting) {
                this.$emit('close');
            }
        },

        async confirm(): Promise<void> {
            if (this.isDeleting) {
                return;
            }

            this.isDeleting = true;
            this.hasError = false;

            try {
                await this.remove();

                this.$emit('deleted');
            } catch {
                this.hasError = true;
            } finally {
                this.isDeleting = false;
            }
        },
    },
});
