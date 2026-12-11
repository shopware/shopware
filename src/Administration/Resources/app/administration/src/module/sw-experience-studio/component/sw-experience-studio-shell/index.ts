import type { RouteLocationRaw } from 'vue-router';
import template from './sw-experience-studio-shell.html.twig';
import './sw-experience-studio-shell.scss';
import { getExperienceStudioShellStore } from '../../store/experience-studio-shell.store';

type ShellArea = 'overview' | 'editor';

interface ShellToolbarItem {
    area: ShellArea;
    icon: string;
    label: string;
    to: RouteLocationRaw;
}

/**
 * The frame of the Experience Studio: the main toolbar on the left that changes between the Overview and the editor,
 * and the content of the current area next to it. The module runs without the navigation of the Administration, so
 * the toolbar also has the way back.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        area: {
            type: String as PropType<ShellArea>,
            required: true,
            validator(value: string): boolean {
                return ['overview', 'editor'].includes(value);
            },
        },
    },

    computed: {
        toolbarItems(): ShellToolbarItem[] {
            return [
                {
                    area: 'overview',
                    icon: 'regular-layout',
                    label: this.$t('sw-experience-studio.shell.overview'),
                    to: {
                        name: 'sw.experience.studio.index',
                        query: getExperienceStudioShellStore().overviewQuery,
                    },
                },
                {
                    area: 'editor',
                    icon: 'regular-folder',
                    label: this.$t('sw-experience-studio.shell.editor'),
                    to: { name: 'sw.experience.studio.editor' },
                },
            ];
        },

        administrationRoute(): RouteLocationRaw {
            return { name: 'core' };
        },
    },
});
