import type { RouteLocationNormalized } from 'vue-router';
import './store/experience-studio-workspace.store';
import defaultSearchConfiguration from './default-search-configuration';

import './acl';
import './store/experience-studio-editor.store';
import './store/experience-studio-element-type.store';
import './store/experience-studio-mapping-candidate.store';
import './store/experience-studio-style-option.store';

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register('sw-experience-studio-detail', () => import('./page/sw-experience-studio-detail'));

/** @private @sw-package discovery */
Shopware.Component.register('sw-experience-studio-preview-tab', () => import('./page/sw-experience-studio-preview-tab'));

/**
 * The editor of one item outside of a workspace. It shares the editing logic of the canvas editor.
 *
 * @private
 * @sw-package discovery
 */
Shopware.Component.extend(
    'sw-experience-studio-single-editor',
    'sw-experience-studio-detail',
    () => import('./page/sw-experience-studio-single-editor'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register('sw-experience-studio-overview', () => import('./page/sw-experience-studio-overview'));

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register('sw-experience-studio-shell', () => import('./component/sw-experience-studio-shell'));

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-overview-filter-menu',
    () => import('./component/sw-experience-studio-overview-filter-menu'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-overview-create-modal',
    () => import('./component/sw-experience-studio-overview-create-modal'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register('sw-experience-studio-toolbar', () => import('./component/sw-experience-studio-toolbar'));

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-layout-picker',
    () => import('./component/sw-experience-studio-layout-picker'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register('sw-experience-studio-canvas', () => import('./component/sw-experience-studio-canvas'));

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-single-frame',
    () => import('./component/sw-experience-studio-single-frame'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-frame-toolbar',
    () => import('./component/sw-experience-studio-frame-toolbar'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register('sw-experience-studio-frame-menu', () => import('./component/sw-experience-studio-frame-menu'));

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-settings-panel',
    () => import('./component/sw-experience-studio-settings-panel'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-panel-resizer',
    () => import('./component/sw-experience-studio-panel-resizer'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-icon-button',
    () => import('./component/sw-experience-studio-icon-button'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-viewport-switch',
    () => import('./component/sw-experience-studio-viewport-switch'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-layout-tree',
    () => import('./component/sw-experience-studio-layout-tree'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-preview-list',
    () => import('./component/sw-experience-studio-preview-list'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-sidebar-tree',
    () => import('./component/sw-experience-studio-sidebar-tree'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-sidebar-tree-node',
    () => import('./component/sw-experience-studio-sidebar-tree-node'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register('sw-experience-studio-preview', () => import('./component/sw-experience-studio-preview'));

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-element-settings',
    () => import('./component/sw-experience-studio-element-settings'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-translation-settings',
    () => import('./component/sw-experience-studio-translation-settings'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-grid-editor',
    () => import('./component/sw-experience-studio-grid-editor'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-settings-fields',
    () => import('./component/sw-experience-studio-settings-fields'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-box-spacing-field',
    () => import('./component/sw-experience-studio-box-spacing-field'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-media-collection-field',
    () => import('./component/sw-experience-studio-media-collection-field'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-element-picker',
    () => import('./component/sw-experience-studio-element-picker'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-mapping-modal',
    () => import('./component/sw-experience-studio-mapping-modal'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-inline-text-field',
    () => import('./component/sw-experience-studio-inline-text-field'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-create-wizard',
    () => import('./component/sw-experience-studio-create-wizard'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-assignment-modal',
    () => import('./component/sw-experience-studio-assignment-modal'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-workspace-intro',
    () => import('./component/sw-experience-studio-workspace-intro'),
);

/**
 * @private
 * @sw-package discovery
 */
Shopware.Component.register(
    'sw-experience-studio-workspace-list',
    () => import('./component/sw-experience-studio-workspace-list'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-nav',
    () => import('./component/sw-experience-studio-overview-nav'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-nav-group',
    () => import('./component/sw-experience-studio-overview-nav-group'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-confirm-delete-modal',
    () => import('./component/sw-experience-studio-overview-confirm-delete-modal'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-header',
    () => import('./component/sw-experience-studio-overview-header'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-toolbar',
    () => import('./component/sw-experience-studio-overview-toolbar'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-column-menu',
    () => import('./component/sw-experience-studio-overview-column-menu'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-filter-pills',
    () => import('./component/sw-experience-studio-overview-filter-pills'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-grid',
    () => import('./component/sw-experience-studio-overview-grid'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-card',
    () => import('./component/sw-experience-studio-overview-card'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-table',
    () => import('./component/sw-experience-studio-overview-table'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-details',
    () => import('./component/sw-experience-studio-overview-details'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-item-status',
    () => import('./component/sw-experience-studio-overview-item-status'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-empty-value',
    () => import('./component/sw-experience-studio-overview-empty-value'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-bulk-bar',
    () => import('./component/sw-experience-studio-overview-bulk-bar'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-item-menu',
    () => import('./component/sw-experience-studio-overview-item-menu'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-delete-modal',
    () => import('./component/sw-experience-studio-overview-delete-modal'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-assignment-flyout',
    () => import('./component/sw-experience-studio-overview-assignment-flyout'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-assignment-row',
    () => import('./component/sw-experience-studio-overview-assignment-row'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-default-row',
    () => import('./component/sw-experience-studio-overview-default-row'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-default-modal',
    () => import('./component/sw-experience-studio-overview-default-modal'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-saved-view-list',
    () => import('./component/sw-experience-studio-overview-saved-view-list'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-saved-view-modal',
    () => import('./component/sw-experience-studio-overview-saved-view-modal'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-item-labels',
    () => import('./component/sw-experience-studio-overview-item-labels'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-label-chip',
    () => import('./component/sw-experience-studio-overview-label-chip'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-label-list',
    () => import('./component/sw-experience-studio-overview-label-list'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-label-menu',
    () => import('./component/sw-experience-studio-overview-label-menu'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-label-modal',
    () => import('./component/sw-experience-studio-overview-label-modal'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-workspace-list',
    () => import('./component/sw-experience-studio-overview-workspace-list'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-workspace-modal',
    () => import('./component/sw-experience-studio-overview-workspace-modal'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-overview-workspace-note',
    () => import('./component/sw-experience-studio-overview-workspace-note'),
);

/** @private @sw-package discovery */
Shopware.Component.register(
    'sw-experience-studio-workspace-switcher',
    () => import('./component/sw-experience-studio-workspace-switcher'),
);

/** @private @sw-package discovery */
Shopware.Module.register('sw-experience-studio', {
    type: 'core',
    name: 'experience-studio',
    title: 'sw-experience-studio.general.mainMenuItemGeneral',
    description: 'sw-experience-studio.general.descriptionTextModule',
    color: 'var(--color-pink-500)',
    icon: 'regular-palette',
    favicon: 'icon-module-content.png',
    entity: 'content_layout',

    // The module runs in its own browser tab and has its own main toolbar, so every route hides the navigation of
    // the Administration.
    routes: {
        index: {
            component: 'sw-experience-studio-overview',
            path: 'index',
            meta: {
                privilege: 'experience_studio.viewer',
                noNav: true,
            },
        },
        editor: {
            component: 'sw-experience-studio-detail',
            path: 'editor',
            meta: {
                privilege: 'experience_studio.viewer',
                noNav: true,
            },
        },
        workspace: {
            component: 'sw-experience-studio-detail',
            path: 'workspace/:workspaceId',
            meta: {
                privilege: 'experience_studio.viewer',
                noNav: true,
            },
        },
        // Without an ID, the single editor opens the item that the user last had open there.
        detail: {
            component: 'sw-experience-studio-single-editor',
            path: 'detail/:id?',
            meta: {
                parentPath: 'sw.experience.studio.index',
                privilege: 'experience_studio.viewer',
                noNav: true,
            },
        },
        preview: {
            component: 'sw-experience-studio-preview-tab',
            path: 'preview/:layoutId',
            meta: {
                privilege: 'experience_studio.viewer',
                noNav: true,
            },
            props: {
                default(route: RouteLocationNormalized) {
                    const selection = Object.fromEntries(
                        [
                            'entityId',
                            'languageId',
                            'viewport',
                            'salesChannelId',
                        ].flatMap((key) => {
                            const value = route.query[key];

                            return typeof value === 'string' && value.length > 0 ? [[key, value]] : [];
                        }),
                    );

                    return {
                        layoutId: route.params.layoutId,
                        selection,
                    };
                },
            },
        },
    },

    navigation: [
        {
            id: 'sw-experience-studio',
            label: 'sw-experience-studio.general.mainMenuItemGeneral',
            color: 'var(--color-pink-500)',
            path: 'sw.experience.studio.index',
            // The module has its own main toolbar, so the entry opens it in a new browser tab.
            target: '_blank',
            icon: 'regular-palette',
            position: 5,
            parent: 'sw-content',
            privilege: 'experience_studio.viewer',
        },
    ],

    defaultSearchConfiguration,
});
