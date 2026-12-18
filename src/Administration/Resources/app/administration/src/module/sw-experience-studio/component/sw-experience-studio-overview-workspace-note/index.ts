import type {
    ContentSystemLayoutOverviewItem,
    ContentSystemLayoutOverviewItemWorkspace,
} from 'src/core/service/api/content-system-layout-overview.api.service';
import { getWorkspaceNotes } from '../../util/layout-overview-workspace.util';
import template from './sw-experience-studio-overview-workspace-note.html.twig';
import './sw-experience-studio-overview-workspace-note.scss';

/**
 * The workspace notes of an item: one note for each workspace that changed the item or created it. A note names its
 * workspace and opens it. An item without such a workspace shows nothing.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        item: {
            type: Object as PropType<ContentSystemLayoutOverviewItem>,
            required: true,
        },
        /** The workspace whose list shows the item; this workspace gets no note. */
        activeWorkspaceId: {
            type: String as PropType<string | null>,
            required: false,
            default: null,
        },
        /** `card` lies on the picture of a card, `cell` stands in a table cell or in the details. */
        variant: {
            type: String as PropType<'card' | 'cell'>,
            required: false,
            default: 'card',
        },
    },

    emits: ['open-workspace'],

    computed: {
        notes(): { workspace: ContentSystemLayoutOverviewItemWorkspace; text: string }[] {
            return getWorkspaceNotes(this.item, this.activeWorkspaceId).map((workspace) => ({
                workspace,
                text: this.$t(
                    workspace.change === 'new'
                        ? 'sw-experience-studio.overview.workspace.noteNew'
                        : 'sw-experience-studio.overview.workspace.noteChanged',
                    { name: workspace.name },
                ),
            }));
        },
    },
});
