import type {
    ContentSystemLayoutLabel,
    ContentSystemLayoutLabelColor,
} from 'src/core/service/api/content-system-layout-label.api.service';
import { LAYOUT_LABEL_COLORS, findLabelByName, getNextLabelColor } from '../../util/layout-overview-label.util';
import { LAYOUT_OVERVIEW_ERROR, getLayoutOverviewErrorCode } from '../../util/layout-overview-error.util';
import { LAYOUT_OVERVIEW_MAX_NAME_LENGTH } from '../../util/layout-overview.util';
import template from './sw-experience-studio-overview-label-modal.html.twig';
import './sw-experience-studio-overview-label-modal.scss';

const SNIPPET = 'sw-experience-studio.overview.label.modal';

/**
 * Creates, changes or deletes a label of the Overview. Without `label` it creates a label, with `label` it changes the name
 * and the colour of this label. Before it deletes a label, it tells the merchant that the delete removes the label from all
 * items, and the merchant confirms. With the mode `delete` it shows only this confirmation.
 *
 * The component calls the API itself and emits `saved` with the label, `deleted` with the id of the label, and `close`.
 * `labels` are all labels: the modal suggests a colour that no label has, and it does not save a name that a different label
 * has.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        label: {
            type: Object as PropType<ContentSystemLayoutLabel | null>,
            required: false,
            default: null,
        },
        labels: {
            type: Array as PropType<ContentSystemLayoutLabel[]>,
            required: false,
            default: () => [],
        },
        mode: {
            type: String as PropType<'edit' | 'delete'>,
            required: false,
            default: 'edit',
        },
    },

    emits: [
        'saved',
        'deleted',
        'close',
    ],

    data() {
        return {
            name: this.label?.name ?? '',
            color: this.label?.color ?? getNextLabelColor(this.labels),
            isConfirmingDelete: this.mode === 'delete' && this.label !== null,
            isProcessing: false,
            errorSnippet: null as string | null,
        };
    },

    computed: {
        colors(): readonly ContentSystemLayoutLabelColor[] {
            return LAYOUT_LABEL_COLORS;
        },

        title(): string {
            if (this.isConfirmingDelete) {
                return this.$t(`${SNIPPET}.titleDelete`);
            }

            return this.$t(this.label ? `${SNIPPET}.titleEdit` : `${SNIPPET}.titleCreate`);
        },

        trimmedName(): string {
            return this.name.trim();
        },

        hasNameOfOtherLabel(): boolean {
            const other = findLabelByName(this.labels, this.name);

            return other !== undefined && other.id !== this.label?.id;
        },

        /** Why the name cannot be used, shown at the name field. */
        nameError(): { detail: string } | null {
            if (this.trimmedName.length > LAYOUT_OVERVIEW_MAX_NAME_LENGTH) {
                return { detail: this.$t(`${SNIPPET}.nameTooLong`) };
            }

            return this.hasNameOfOtherLabel ? { detail: this.$t(`${SNIPPET}.error.nameNotUnique`) } : null;
        },

        isValid(): boolean {
            return this.trimmedName !== '' && this.nameError === null;
        },

        itemCount(): number {
            return this.label?.itemCount ?? 0;
        },
    },

    methods: {
        onModalRootChange(isOpen: boolean): void {
            if (!isOpen) {
                this.onClose();
            }
        },

        onClose(): void {
            if (!this.isProcessing) {
                this.$emit('close');
            }
        },

        onCancelDelete(): void {
            if (this.mode === 'delete') {
                this.onClose();

                return;
            }

            this.errorSnippet = null;
            this.isConfirmingDelete = false;
        },

        onRequestDelete(): void {
            this.errorSnippet = null;
            this.isConfirmingDelete = true;
        },

        async save(): Promise<void> {
            if (!this.isValid || this.isProcessing) {
                return;
            }

            const service = Shopware.Service('contentSystemLayoutLabelService');
            const data = { name: this.trimmedName, color: this.color };

            this.errorSnippet = null;
            this.isProcessing = true;

            try {
                const saved = this.label ? await service.updateLabel(this.label.id, data) : await service.createLabel(data);

                this.$emit('saved', saved);
            } catch (error) {
                this.errorSnippet = this.getSaveErrorSnippet(getLayoutOverviewErrorCode(error));
            } finally {
                this.isProcessing = false;
            }
        },

        getSaveErrorSnippet(code: string | null): string {
            if (code === LAYOUT_OVERVIEW_ERROR.labelNameNotUnique) {
                return `${SNIPPET}.error.nameNotUnique`;
            }

            return code === LAYOUT_OVERVIEW_ERROR.labelNotFound
                ? `${SNIPPET}.error.notFound`
                : `${SNIPPET}.error.saveFailed`;
        },

        async deleteLabel(): Promise<void> {
            if (!this.label || this.isProcessing) {
                return;
            }

            this.errorSnippet = null;
            this.isProcessing = true;

            try {
                await Shopware.Service('contentSystemLayoutLabelService').deleteLabel(this.label.id);

                this.$emit('deleted', this.label.id);
            } catch (error) {
                // A different user deleted the label already, so it is gone as the merchant wanted.
                if (getLayoutOverviewErrorCode(error) === LAYOUT_OVERVIEW_ERROR.labelNotFound) {
                    this.$emit('deleted', this.label.id);

                    return;
                }

                this.errorSnippet = `${SNIPPET}.error.deleteFailed`;
            } finally {
                this.isProcessing = false;
            }
        },
    },
});
