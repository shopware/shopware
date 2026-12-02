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

/**
 * Renders an entry point that opens a Nexus wizard in a modal of the Nexus service app.
 * It shows only while the app is active and the user has the privileges for it.
 * The wizard location tells the app which entry point and page opened it.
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

        // The page that opened the wizard, when an entry point is placed on several pages
        source: {
            type: String,
            required: false,
            default: null,
        },
    },

    computed: {
        config(): NexusEntryPoint {
            return NEXUS_ENTRY_POINTS[this.entryPoint];
        },

        locationId(): string {
            return this.source ? `${this.config.locationId}-${this.source}` : this.config.locationId;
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

    methods: {
        openWizard(): void {
            if (!this.nexusExtension) {
                return;
            }

            Shopware.Store.get('modals').openModal({
                locationId: this.locationId,
                // The modal renderer translates the title
                title: this.config.label,
                variant: 'large',
                closable: true,
                showHeader: true,
                showFooter: false,
                baseUrl: this.nexusExtension.baseUrl,
            });
        },
    },
});
