import { useId } from 'vue';
import template from './sw-experience-studio-workspace-intro.html.twig';
import './sw-experience-studio-workspace-intro.scss';

/**
 * What a workspace is for, in the middle of a canvas that has no workspace yet: a drawing of pages that fan out, a
 * headline, a sentence on what a workspace holds, and what a team does with one. A user who can change workspaces
 * creates one here.
 *
 * The intro emits that the merchant wants a workspace; the editor page brings the dialog.
 * The drawing and the list of points are a design of the Experience Studio that Meteor's empty state has no room for.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: ['acl'],

    emits: ['create'],

    setup() {
        return { titleId: useId() };
    },

    data() {
        return {
            /** The pages of the drawing in the order they stack: the front page lies on the two that fan out behind it. */
            pages: [
                'left',
                'right',
                'front',
            ],
        };
    },

    computed: {
        /** A user with the editor role creates workspaces. */
        allowCreate(): boolean {
            return this.acl.can('experience_studio.editor');
        },

        points(): { icon: string; text: string }[] {
            return [
                {
                    icon: 'regular-eye-slash',
                    text: this.$t('sw-experience-studio.workspace.intro.pointEdit'),
                },
                {
                    icon: 'regular-check-circle',
                    text: this.$t('sw-experience-studio.workspace.intro.pointReview'),
                },
                {
                    icon: 'regular-calendar',
                    text: this.$t('sw-experience-studio.workspace.intro.pointPublish'),
                },
            ];
        },
    },
});
