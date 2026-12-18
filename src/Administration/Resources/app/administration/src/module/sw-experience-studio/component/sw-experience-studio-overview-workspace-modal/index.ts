import type { ContentSystemLayoutOverviewWorkspace } from 'src/core/service/api/content-system-layout-overview.api.service';
import { getExperienceStudioWorkspaceStore } from '../../store/experience-studio-workspace.store';
import { LAYOUT_OVERVIEW_MAX_NAME_LENGTH } from '../../util/layout-overview.util';
import template from './sw-experience-studio-overview-workspace-modal.html.twig';
import './sw-experience-studio-overview-workspace-modal.scss';

const SNIPPET = 'sw-experience-studio.overview.workspace.modal';

/**
 * The dialog of the Overview that creates a workspace: an empty one, or one with the selected items. With `workspace`
 * it renames this workspace instead. The merchant enters the name, and the dialog saves the workspace through the
 * store of the editor, so a workspace from the Overview is the same as one from the canvas. It emits `created` with
 * the id of the new workspace, `renamed` with the id of the renamed workspace, and `close`.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        /** The workspace to rename; `null` creates a workspace. */
        workspace: {
            type: Object as PropType<ContentSystemLayoutOverviewWorkspace | null>,
            required: false,
            default: null,
        },
        /** The layouts that the new workspace shows. */
        layoutIds: {
            type: Array as PropType<string[]>,
            required: false,
            default: (): string[] => [],
        },
    },

    emits: [
        'created',
        'renamed',
        'close',
    ],

    data() {
        return {
            name: this.workspace?.name ?? '',
            isSaving: false,
            hasSaveError: false,
        };
    },

    computed: {
        title(): string {
            return this.$t(this.workspace ? `${SNIPPET}.titleRename` : `${SNIPPET}.title`);
        },

        saveLabel(): string {
            return this.$t(this.workspace ? 'global.default.save' : `${SNIPPET}.create`);
        },

        saveErrorText(): string {
            if (this.workspace) {
                return this.$t(`${SNIPPET}.renameFailed`, { name: this.workspace.name });
            }

            return this.$t(`${SNIPPET}.failed`, { name: this.trimmedName });
        },

        trimmedName(): string {
            return this.name.trim();
        },

        isNameTooLong(): boolean {
            return this.trimmedName.length > LAYOUT_OVERVIEW_MAX_NAME_LENGTH;
        },

        isValid(): boolean {
            return this.trimmedName !== '' && !this.isNameTooLong;
        },
    },

    methods: {
        onModalRootChange(isOpen: boolean): void {
            if (!isOpen) {
                this.onCancel();
            }
        },

        onCancel(): void {
            if (!this.isSaving) {
                this.$emit('close');
            }
        },

        async save(): Promise<void> {
            this.hasSaveError = false;

            if (!this.isValid || this.isSaving) {
                return;
            }

            this.isSaving = true;

            try {
                const store = getExperienceStudioWorkspaceStore();

                if (this.workspace) {
                    await store.rename(this.workspace.id, this.trimmedName);
                    this.$emit('renamed', this.workspace.id);

                    return;
                }

                const workspace = await store.create(this.trimmedName, this.layoutIds);

                this.$emit('created', workspace.id);
            } catch {
                this.hasSaveError = true;
            } finally {
                this.isSaving = false;
            }
        },
    },
});
