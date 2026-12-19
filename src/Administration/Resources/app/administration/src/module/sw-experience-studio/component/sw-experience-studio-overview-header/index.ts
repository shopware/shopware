import type { ContentSystemLayoutOverviewWorkspace } from 'src/core/service/api/content-system-layout-overview.api.service';
import template from './sw-experience-studio-overview-header.html.twig';
import './sw-experience-studio-overview-header.scss';

/**
 * The header of the list of the Overview: the name of the list with its number of items, and the button that creates
 * an item. The list of a workspace names who created the workspace and has the button that opens its canvas.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        /** The id of the heading, which names the list for the region around it. */
        headingId: {
            type: String,
            required: true,
        },
        heading: {
            type: String,
            required: true,
        },
        count: {
            type: Number,
            required: true,
        },
        /** The workspace whose list the Overview shows. */
        workspace: {
            type: Object as PropType<ContentSystemLayoutOverviewWorkspace | null>,
            required: false,
            default: null,
        },
        /** The words of the create button, which name the kind of the new item. */
        createLabel: {
            type: String,
            required: true,
        },
        allowCreate: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    emits: {
        create: () => true,
        'open-workspace': (workspaceId: string) => typeof workspaceId === 'string',
    },

    computed: {
        /** The name of the creator of the workspace, split for the initials its picture shows without an image. */
        creatorName(): { firstName: string; lastName: string } {
            const [firstName = '', ...rest] = (this.workspace?.createdBy?.name ?? '').split(' ');

            return { firstName, lastName: rest.join(' ') };
        },
    },
});
