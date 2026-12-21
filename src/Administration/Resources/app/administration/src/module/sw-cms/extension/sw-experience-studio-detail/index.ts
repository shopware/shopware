import type { ContentElementNode } from 'src/core/service/content-element.types';

/**
 * The members of the editor page that the override uses.
 */
type ExperienceStudioDetail = {
    openLayouts: Array<{ layout: { layout: ContentElementNode[] } }>;
    diagnoseLayout: () => Promise<void>;
    $super: (name: string, ...args: unknown[]) => unknown;
};

/**
 * Opens a layout the creation wizard started from an old CMS page with the migrated tree. The layout stays unsaved,
 * so its preview shows the migrated elements, its problems are shown, and saving makes the author complete what the
 * save requires.
 *
 * @private
 * @sw-package discovery
 */
Shopware.Component.override('sw-experience-studio-detail', {
    provide() {
        return {
            // The creation wizard offers starting from an old CMS page only here, where a migrated layout opens.
            canOpenMigratedLayout: true,
        };
    },

    methods: {
        onCreateWizardComplete(
            this: ExperienceStudioDetail,
            payload: { name: string; type: string; layout?: ContentElementNode[] },
        ): void {
            const openLayoutCount = this.openLayouts.length;

            this.$super('onCreateWizardComplete', payload);

            const created = this.openLayouts.length > openLayoutCount ? this.openLayouts[this.openLayouts.length - 1] : null;
            if (created && payload.layout) {
                created.layout.layout = payload.layout;
                // Opening the layout diagnosed it while it was still empty.
                void this.diagnoseLayout();
            }
        },
    },
});
