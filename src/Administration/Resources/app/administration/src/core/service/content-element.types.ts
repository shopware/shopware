/**
 * A context entry an element consumes.
 *
 * A data mapping is keyed in `acceptsContext` by its destination property and carries a typed `source` reference.
 * Ordinary context consumers continue to read from their map key.
 *
 * @private
 * @sw-package discovery
 */
export interface ContentElementContextConsumer {
    type: 'single' | 'collection';
    required: boolean;
    redistribute?: boolean;
    consumerAlias?: string | null;
    propertyAlias?: string | null;
    scope?: 'parent' | 'root' | 'item';
    source?: { type: string; id: string; config?: Record<string, unknown>; path?: string };
}

/**
 * @private
 * @sw-package discovery
 */
export interface ContentElementNode {
    id: string;
    component: string;
    properties?: Record<string, unknown>;
    style?: Record<string, unknown>;
    dataRequirements?: unknown;
    slots?: Record<string, ContentElementNode[]>;
    providesContext?: unknown;
    acceptsContext?: Record<string, ContentElementContextConsumer>;
    attributedSpecifications?: Record<string, string>;
}
