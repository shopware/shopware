import type {
    ContentSystemLayoutOverviewSavedView,
    ContentSystemLayoutOverviewSavedViewState,
    ContentSystemLayoutOverviewSavedViewUpdatePayload,
} from 'src/core/service/api/content-system-layout-overview-view.api.service';
import { LAYOUT_OVERVIEW_ERROR, getLayoutOverviewErrorCode } from '../../util/layout-overview-error.util';
import { LAYOUT_OVERVIEW_MAX_NAME_LENGTH } from '../../util/layout-overview.util';
import template from './sw-experience-studio-overview-saved-view-modal.html.twig';
import './sw-experience-studio-overview-saved-view-modal.scss';

/**
 * The dialog of a saved view of the Overview. Without a `view` it saves `state` as a new view: the merchant enters a
 * name and chooses if all users see the view. With a `view` it renames this view, or shares it or makes it personal
 * again; what the view stores stays the same then.
 *
 * Only the user who created a view can change it. The server checks this, so the dialog only tells that it could not
 * save. Only a user who can change items can share a view: for a different user, the dialog offers no sharing and
 * saves a new view as personal, and the server rejects a shared one too.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: ['acl'],

    props: {
        /** The view to rename or share; `null` to save a new view. */
        view: {
            type: Object as PropType<ContentSystemLayoutOverviewSavedView | null>,
            required: false,
            default: null,
        },

        /** What a new view stores. A new view cannot be saved without it. */
        state: {
            type: Object as PropType<ContentSystemLayoutOverviewSavedViewState | null>,
            required: false,
            default: null,
        },
    },

    emits: [
        'saved',
        'close',
    ],

    data() {
        return {
            name: this.view?.name ?? '',
            shared: this.view?.shared ?? false,
            isSaving: false,
            /** The snippet of the error of the last save; empty while there is none. */
            saveError: '' as '' | 'failed' | 'limitReached',
        };
    },

    computed: {
        isNew(): boolean {
            return this.view === null;
        },

        allowShare(): boolean {
            return this.acl.can('experience_studio.editor');
        },

        title(): string {
            return this.$t(`sw-experience-studio.overview.savedView.modal.${this.isNew ? 'titleCreate' : 'titleEdit'}`);
        },

        trimmedName(): string {
            return this.name.trim();
        },

        isNameTooLong(): boolean {
            return this.trimmedName.length > LAYOUT_OVERVIEW_MAX_NAME_LENGTH;
        },

        isValid(): boolean {
            return this.trimmedName !== '' && !this.isNameTooLong && (!this.isNew || this.state !== null);
        },

        /** What the merchant changed of the view; nothing of a new view. */
        changes(): ContentSystemLayoutOverviewSavedViewUpdatePayload {
            if (this.view === null) {
                return {};
            }

            return {
                ...(this.trimmedName !== this.view.name ? { name: this.trimmedName } : {}),
                ...(this.allowShare && this.shared !== this.view.shared ? { shared: this.shared } : {}),
            };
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
            this.saveError = '';

            if (!this.isValid || this.isSaving) {
                return;
            }

            if (this.view !== null && Object.keys(this.changes).length === 0) {
                this.$emit('close');

                return;
            }

            this.isSaving = true;

            try {
                this.$emit('saved', await this.sendView());
            } catch (error) {
                // A user saves a limited number of views, so a new one needs a delete first.
                const isLimitReached = getLayoutOverviewErrorCode(error) === LAYOUT_OVERVIEW_ERROR.savedViewLimitReached;

                this.saveError = isLimitReached ? 'limitReached' : 'failed';
            } finally {
                this.isSaving = false;
            }
        },

        sendView(): Promise<ContentSystemLayoutOverviewSavedView> {
            const service = Shopware.Service('contentSystemLayoutOverviewViewService');

            if (this.view !== null) {
                return service.updateView(this.view.id, this.changes);
            }

            if (this.state === null) {
                return Promise.reject(new Error('A new view needs the state of the Overview.'));
            }

            return service.createView({
                name: this.trimmedName,
                shared: this.allowShare && this.shared,
                state: this.state,
            });
        },
    },
});
