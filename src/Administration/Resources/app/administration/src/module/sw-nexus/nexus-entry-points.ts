/**
 * @sw-package framework
 *
 * The in-Admin entry points that open a Nexus wizard. The wizard itself is rendered by the
 * Nexus service app in a modal, under the location id of its entry point.
 */

/**
 * @private
 */
export const NEXUS_APP_NAME = 'ShopwareNexusIngestionService';

/**
 * @private
 */
export const NEXUS_ENTRY_POINT_PRIVILEGE = 'sw-nexus.editor';

/**
 * @private
 */
export type NexusEntryPointName = 'low-stock-alert' | 'pim-sync' | 'order-sync' | 'marketing-sync';

/**
 * @private
 */
export interface NexusEntryPoint {
    // Location id the Nexus app renders its wizard under
    locationId: string;
    label: string;
    description: string | null;
}

/**
 * @private
 */
export const NEXUS_ENTRY_POINTS: Record<NexusEntryPointName, NexusEntryPoint> = {
    'low-stock-alert': {
        locationId: 'nexus-wizard-low-stock-alert',
        label: 'sw-nexus.entryPoint.lowStockAlert.label',
        description: null,
    },
    'pim-sync': {
        locationId: 'nexus-wizard-pim-sync',
        label: 'sw-nexus.entryPoint.pimSync.label',
        description: 'sw-nexus.entryPoint.pimSync.description',
    },
    'order-sync': {
        locationId: 'nexus-wizard-order-sync',
        label: 'sw-nexus.entryPoint.orderSync.label',
        description: 'sw-nexus.entryPoint.orderSync.description',
    },
    'marketing-sync': {
        locationId: 'nexus-wizard-marketing-sync',
        label: 'sw-nexus.entryPoint.marketingSync.label',
        description: null,
    },
};
