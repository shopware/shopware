import type { RouteLocationRaw } from 'vue-router';
import template from './sw-experience-studio-shell.html.twig';
import './sw-experience-studio-shell.scss';
import { getExperienceStudioShellStore } from '../../store/experience-studio-shell.store';

type ShellArea = 'overview' | 'single' | 'editor';

interface ShellToolbarItem {
    area: ShellArea;
    icon: string;
    label: string;
    to: RouteLocationRaw;
}

/**
 * The frame of the Experience Studio: the main toolbar on the left that changes between the Overview, the single
 * editor and the canvas of the workspaces, and the content of the current area next to it.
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
                return [
                    'overview',
                    'single',
                    'editor',
                ].includes(value);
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
                    // Without an item, the single editor opens the item that the user last had open there.
                    area: 'single',
                    icon: 'regular-layer-group',
                    label: this.$t('sw-experience-studio.shell.singleEditor'),
                    to: { name: 'sw.experience.studio.detail' },
                },
                {
                    area: 'editor',
                    icon: 'regular-tools',
                    label: this.$t('sw-experience-studio.shell.workspaces'),
                    to: { name: 'sw.experience.studio.editor' },
                },
            ];
        },
    },
});
