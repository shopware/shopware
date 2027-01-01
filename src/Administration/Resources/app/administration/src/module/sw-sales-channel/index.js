/**
 * @sw-package discovery
 */

import './service/export-template.service';
import './product-export-templates';
import './agentic-product-export-templates';
import './service/domain-link.service';
import './service/sales-channel-file.api.service';
import './service/sales-channel-product-assignment.api.service';
import './service/sales-channel-favorites.service';
import './service/test-session.api.service';
import './component/structure/sw-admin-menu-extension';
import './acl';

import defaultSearchConfiguration from './default-search-configuration';

const { Module } = Shopware;

/* eslint-disable sw-deprecation-rules/private-feature-declarations */
Shopware.Component.register(
    'sw-sales-channel-defaults-select',
    () => import('./component/sw-sales-channel-defaults-select'),
);
Shopware.Component.register('sw-sales-channel-modal', () => import('./component/sw-sales-channel-modal'));
Shopware.Component.register('sw-sales-channel-modal-grid', () => import('./component/sw-sales-channel-modal-grid'));
Shopware.Component.register('sw-sales-channel-modal-detail', () => import('./component/sw-sales-channel-modal-detail'));
Shopware.Component.register('sw-sales-channel-detail-domains', () => import('./component/sw-sales-channel-detail-domains'));
Shopware.Component.register(
    'sw-sales-channel-detail-hreflang',
    () => import('./component/sw-sales-channel-detail-hreflang'),
);
Shopware.Component.register('sw-sales-channel-detail', () => import('./page/sw-sales-channel-detail'));
Shopware.Component.extend(
    'sw-sales-channel-create',
    'sw-sales-channel-detail',
    () => import('./page/sw-sales-channel-create'),
);
Shopware.Component.register('sw-sales-channel-list', () => import('./page/sw-sales-channel-list'));
Shopware.Component.register('sw-sales-channel-detail-base', () => import('./view/sw-sales-channel-detail-base'));
Shopware.Component.register('sw-sales-channel-detail-products', () => import('./view/sw-sales-channel-detail-products'));
Shopware.Component.register(
    'sw-sales-channel-detail-agentic-files',
    () => import('./view/sw-sales-channel-detail-agentic-files'),
);
Shopware.Component.register(
    'sw-sales-channel-detail-agentic-file',
    () => import('./view/sw-sales-channel-detail-agentic-file'),
);
Shopware.Component.register('sw-sales-channel-detail-analytics', () => import('./view/sw-sales-channel-detail-analytics'));
Shopware.Component.extend(
    'sw-sales-channel-create-base',
    'sw-sales-channel-detail-base',
    () => import('./view/sw-sales-channel-create-base'),
);
Shopware.Component.register(
    'sw-sales-channel-detail-product-comparison',
    () => import('./view/sw-sales-channel-detail-product-comparison'),
);
Shopware.Component.register(
    'sw-sales-channel-detail-product-comparison-preview',
    () => import('./view/sw-sales-channel-detail-product-comparison-preview'),
);
Shopware.Component.register(
    'sw-sales-channel-detail-agentic-commerce-integration',
    () => import('./view/sw-sales-channel-detail-agentic-commerce-integration'),
);
Shopware.Component.register(
    'sw-agentic-commerce-tracking-config',
    () => import('./component/sw-agentic-commerce-tracking-config'),
);
Shopware.Component.register(
    'sw-sales-channel-detail-product-export-insights',
    () => import('./view/sw-sales-channel-detail-product-export-insights'),
);
Shopware.Component.register(
    'sw-sales-channel-products-assignment-modal',
    () => import('./component/sw-sales-channel-products-assignment-modal'),
);
Shopware.Component.register(
    'sw-sales-channel-products-assignment-single-products',
    () => import('./component/sw-sales-channel-products-assignment-single-products'),
);
Shopware.Component.register(
    'sw-sales-channel-products-assignment-dynamic-product-groups',
    () => import('./component/sw-sales-channel-products-assignment-dynamic-product-groups'),
);
Shopware.Component.register(
    'sw-sales-channel-product-assignment-categories',
    () => import('./component/sw-sales-channel-product-assignment-categories'),
);
Shopware.Component.register('sw-sales-channel-menu', () => import('./component/structure/sw-sales-channel-menu'));

Shopware.Component.register('sw-sales-channel-measurement', () => import('./component/sw-sales-channel-measurement'));
Shopware.Component.register(
    'sw-sales-channel-detail-test-mode',
    () => import('./component/sw-sales-channel-detail-test-mode'),
);
Shopware.Component.register(
    'sw-sales-channel-test-mode-modal',
    () => import('./component/sw-sales-channel-test-mode-modal'),
);
/* eslint-enable sw-deprecation-rules/private-feature-declarations */

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
Module.register('sw-sales-channel', {
    type: 'core',
    name: 'sales-channel',
    title: 'sw-sales-channel.general.titleMenuItems',
    description: 'The module for managing Sales Channels.',
    version: '1.0.0',
    targetVersion: '1.0.0',
    color: 'var(--sw-color-module-neutral-default)',
    icon: 'regular-storefront',
    entity: 'sales_channel',

    searchMatcher: (regex, labelType, manifest) => {
        const match = labelType.toLowerCase().match(regex);

        if (!match) {
            return false;
        }

        return [
            {
                name: manifest.name,
                icon: manifest.icon,
                color: manifest.color,
                label: labelType,
                entity: manifest.entity,
                route: manifest.routes.list,
                privilege: manifest.routes.list?.meta.privilege,
            },
        ];
    },

    routes: {
        detail: {
            component: 'sw-sales-channel-detail',
            path: 'detail/:id',
            meta: {
                parentPath: 'sw.sales.channel.list',
                privilege: 'sales_channel.viewer',
            },
            redirect: {
                name: 'sw.sales.channel.detail.base',
            },
            children: {
                base: {
                    component: 'sw-sales-channel-detail-base',
                    path: 'base',
                    meta: {
                        parentPath: 'sw.sales.channel.list',
                        privilege: 'sales_channel.viewer',
                    },
                },
                products: {
                    component: 'sw-sales-channel-detail-products',
                    path: 'products',
                    meta: {
                        parentPath: 'sw.sales.channel.list',
                        privilege: 'sales_channel.viewer',
                    },
                },
                agenticFiles: {
                    component: 'sw-sales-channel-detail-agentic-files',
                    path: 'agentic-files',
                    meta: {
                        parentPath: 'sw.sales.channel.list',
                        privilege: 'sales_channel.viewer',
                    },
                },
                agenticFile: {
                    component: 'sw-sales-channel-detail-agentic-file',
                    path: 'agentic-files/:fileName(.*)',
                    meta: {
                        parentPath: 'sw.sales.channel.list',
                        privilege: 'sales_channel.viewer',
                    },
                },
                productComparison: {
                    component: 'sw-sales-channel-detail-product-comparison',
                    path: 'product-comparison',
                    meta: {
                        parentPath: 'sw.sales.channel.list',
                        privilege: 'sales_channel.viewer',
                    },
                },
                analytics: {
                    component: 'sw-sales-channel-detail-analytics',
                    path: 'analytics',
                    meta: {
                        parentPath: 'sw.sales.channel.list',
                        privilege: 'sales_channel.viewer',
                    },
                },
                agenticCommerceIntegration: {
                    component: 'sw-sales-channel-detail-agentic-commerce-integration',
                    path: 'agentic-commerce-integration',
                    meta: {
                        parentPath: 'sw.sales.channel.list',
                        privilege: 'sales_channel.viewer',
                    },
                },
                productExportInsights: {
                    component: 'sw-sales-channel-detail-product-export-insights',
                    path: 'product-export-insights',
                    meta: {
                        parentPath: 'sw.sales.channel.list',
                        privilege: 'sales_channel.viewer',
                    },
                },
            },
        },

        create: {
            component: 'sw-sales-channel-create',
            path: 'create/:typeId',
            redirect: {
                name: 'sw.sales.channel.create.base',
            },
            children: {
                base: {
                    component: 'sw-sales-channel-create-base',
                    path: 'base',
                    meta: {
                        parentPath: 'sw.sales.channel.list',
                        privilege: 'sales_channel.creator',
                    },
                },
            },
        },

        list: {
            component: 'sw-sales-channel-list',
            path: 'list',
            meta: {
                privilege: 'sales_channel.viewer',
            },
        },
    },

    defaultSearchConfiguration,
});
