import type { PropType } from 'vue';

/**
 * @sw-package framework
 */

/**
 * Publishes the ids selected in a list for the Nexus wizards.
 * It renders nothing and is placed outside menus, which unmount when they close,
 * so the ids stay readable while a wizard is open.
 *
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    props: {
        selectedIds: {
            type: Array as PropType<string[]>,
            required: false,
            default: () => [],
        },
    },

    data(): { ids: string[] } {
        return {
            ids: [...this.selectedIds],
        };
    },

    watch: {
        selectedIds(selectedIds: string[]) {
            this.ids = [...selectedIds];
        },
    },

    created() {
        Shopware.ExtensionAPI.publishData({
            id: 'sw-nexus-selection__ids',
            path: 'ids',
            scope: this,
        });
    },

    render() {
        return null;
    },
});
