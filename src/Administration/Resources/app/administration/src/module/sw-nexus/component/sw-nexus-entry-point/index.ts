import type { PropType } from 'vue';
import type { Extension } from 'src/app/store/extensions.store';
import template from './sw-nexus-entry-point.html.twig';
import {
    NEXUS_APP_NAME,
    NEXUS_ENTRY_POINT_PRIVILEGE,
    NEXUS_ENTRY_POINTS,
    type NexusEntryPoint,
    type NexusEntryPointName,
} from '../../nexus-entry-points';

/**
 * @sw-package framework
 */

interface NexusEntryPointContext {
    entryPoint: NexusEntryPointName;
    source: string | null;
    selectedIds: string[];
}

function buildEntryPointContext(
    entryPoint: NexusEntryPointName,
    source: string | null,
    selectedIds: string[],
): NexusEntryPointContext {
    return {
        entryPoint,
        source,
        selectedIds: [...selectedIds],
    };
}

/**
 * Renders an entry point that opens a Nexus wizard in a modal.
 * It shows only while the Nexus service app is active and the user has the privileges for it.
 * The wizard reads which page opened it and the selected ids from the published data set of its entry point.
 *
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: ['acl'],

    props: {
        entryPoint: {
            type: String as PropType<NexusEntryPointName>,
            required: true,
            validator(value: string): boolean {
                return Object.keys(NEXUS_ENTRY_POINTS).includes(value);
            },
        },

        // The privilege the page needs on top of the Nexus one, e.g. `product.editor`
        requiredPrivilege: {
            type: String,
            required: true,
        },

        variant: {
            type: String as PropType<'button' | 'context-menu-item'>,
            required: false,
            default: 'button',
            validator(value: string): boolean {
                return ['button', 'context-menu-item'].includes(value);
            },
        },

        // Which page or list opened the wizard, when an entry point is placed on several pages
        source: {
            type: String,
            required: false,
            default: null,
        },

        selectedIds: {
            type: Array as PropType<string[]>,
            required: false,
            default: () => [],
        },
    },

    data(): { context: NexusEntryPointContext } {
        return {
            context: buildEntryPointContext(this.entryPoint, this.source, this.selectedIds),
        };
    },

    computed: {
        config(): NexusEntryPoint {
            return NEXUS_ENTRY_POINTS[this.entryPoint];
        },

        nexusExtension(): Extension | null {
            const extension = Shopware.Store.get('extensions').extensionsState[NEXUS_APP_NAME];

            if (!extension || extension.type !== 'app' || extension.active === false) {
                return null;
            }

            return extension;
        },

        isVisible(): boolean {
            return (
                this.nexusExtension !== null &&
                this.acl.can(NEXUS_ENTRY_POINT_PRIVILEGE) &&
                this.acl.can(this.requiredPrivilege)
            );
        },

        tooltip(): { message: string; disabled: boolean } {
            return {
                message: this.config.description ? this.$t(this.config.description) : '',
                disabled: !this.config.description,
            };
        },

        analyticsId(): string {
            return `sw-nexus.entry-point.${this.entryPoint}`;
        },
    },

    watch: {
        entryPoint() {
            this.updateContext();
        },

        source() {
            this.updateContext();
        },

        selectedIds() {
            this.updateContext();
        },
    },

    created() {
        this.publishContext();
    },

    methods: {
        updateContext(): void {
            this.context = buildEntryPointContext(this.entryPoint, this.source, this.selectedIds);
        },

        // The data set ids stay literal, so they are tracked in `src/meta/data-sets.json`
        publishContext(): void {
            switch (this.entryPoint) {
                case 'low-stock-alert':
                    Shopware.ExtensionAPI.publishData({
                        id: 'sw-nexus-entry-point__lowStockAlert',
                        path: 'context',
                        scope: this,
                    });
                    break;
                case 'pim-sync':
                    Shopware.ExtensionAPI.publishData({
                        id: 'sw-nexus-entry-point__pimSync',
                        path: 'context',
                        scope: this,
                    });
                    break;
                case 'order-sync':
                    Shopware.ExtensionAPI.publishData({
                        id: 'sw-nexus-entry-point__orderSync',
                        path: 'context',
                        scope: this,
                    });
                    break;
                case 'marketing-sync':
                    Shopware.ExtensionAPI.publishData({
                        id: 'sw-nexus-entry-point__marketingSync',
                        path: 'context',
                        scope: this,
                    });
                    break;
                default:
                    break;
            }
        },

        openWizard(): void {
            if (!this.nexusExtension) {
                return;
            }

            Shopware.Store.get('modals').openModal({
                locationId: this.config.locationId,
                title: this.$t(this.config.label),
                variant: 'large',
                closable: true,
                showHeader: true,
                showFooter: false,
                baseUrl: this.nexusExtension.baseUrl,
            });
        },
    },
});
