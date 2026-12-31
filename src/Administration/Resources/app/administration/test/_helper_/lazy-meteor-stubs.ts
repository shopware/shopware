/**
 * @sw-package framework
 * @private
 */

import fs from 'node:fs';
import path from 'node:path';
import * as setupVue from 'vue';
import * as setupVueI18n from 'vue-i18n';

const METEOR_STUB_EXPORTS = {
    'mt-action-menu': 'MtActionMenu',
    'mt-action-menu-group': 'MtActionMenuGroup',
    'mt-action-menu-item': 'MtActionMenuItem',
    'mt-banner': 'MtBanner',
    'mt-button': 'MtButton',
    'mt-card': 'MtCard',
    'mt-checkbox': 'MtCheckbox',
    'mt-radio-group-root': 'MtRadioGroupRoot',
    'mt-radio-group-list': 'MtRadioGroupList',
    'mt-radio-group-item': 'MtRadioGroupItem',
    'mt-radio-group-card-item': 'MtRadioGroupCardItem',
    'mt-radio-group-custom-item': 'MtRadioGroupCustomItem',
    'mt-radio-group-indicator': 'MtRadioGroupIndicator',
    'mt-colorpicker': 'MtColorpicker',
    'mt-data-table': 'MtDataTable',
    'mt-datepicker': 'MtDatepicker',
    'mt-divider': 'MtDivider',
    'mt-dropdown-menu-portal': 'MtDropdownMenuPortal',
    'mt-dropdown-menu-root': 'MtDropdownMenuRoot',
    'mt-dropdown-menu-sub': 'MtDropdownMenuSub',
    'mt-dropdown-menu-trigger': 'MtDropdownMenuTrigger',
    'mt-email-field': 'MtEmailField',
    'mt-empty-state': 'MtEmptyState',
    'mt-floating-ui': 'MtFloatingUi',
    'mt-help-text': 'MtHelpText',
    'mt-icon': 'MtIcon',
    'mt-inset': 'MtInset',
    'mt-link': 'MtLink',
    'mt-loader': 'MtLoader',
    'mt-number-field': 'MtNumberField',
    'mt-pagination': 'MtPagination',
    'mt-password-field': 'MtPasswordField',
    'mt-popover': 'MtPopover',
    'mt-popover-item': 'MtPopoverItem',
    'mt-popover-item-result': 'MtPopoverItemResult',
    'mt-porgress-bar': 'MtProgressBar',
    'mt-select': 'MtSelect',
    'mt-skeleton-bar': 'MtSkeletonBar',
    'mt-status-dot': 'MtStatusDot',
    'mt-switch': 'MtSwitch',
    'mt-tabs': 'MtTabs',
    'mt-text': 'MtText',
    'mt-text-field': 'MtTextField',
    'mt-textarea': 'MtTextarea',
    'mt-theme-select': 'MtThemeSelect',
    'mt-toast': 'MtToast',
    'mt-text-editor': 'MtTextEditor',
    'mt-tooltip': 'MtTooltip',
} as const;

type MeteorComponent = Record<string, unknown>;

const realComponentToProxy = new WeakMap<MeteorComponent, MeteorComponent>();

let meteorCommonDir: string | null = null;

function getMeteorCommonDir(): string {
    if (meteorCommonDir === null) {
        meteorCommonDir = path.dirname(require.resolve('@shopware-ag/meteor-component-library'));
    }

    return meteorCommonDir;
}

function loadMeteorComponent(exportName: string): MeteorComponent {
    const standaloneChunk = path.join(getMeteorCommonDir(), `${exportName}.js`);
    const load = (): MeteorComponent => {
        if (fs.existsSync(standaloneChunk)) {
            return jest.requireActual<MeteorComponent>(standaloneChunk);
        }

        const library = jest.requireActual<Record<string, MeteorComponent>>('@shopware-ag/meteor-component-library');

        return library[exportName];
    };

    // If a spec called `jest.resetModules()`, loading Meteor into the reset registry would bind it to a
    // second copy of Vue whose `currentRenderingInstance` differs from `@vue/test-utils`'s Vue instance.
    if (jest.requireActual<typeof setupVue>('vue') === setupVue) {
        return load();
    }

    let component!: MeteorComponent;

    jest.isolateModules(() => {
        jest.doMock('vue', () => setupVue);
        jest.doMock('vue-i18n', () => setupVueI18n);

        try {
            component = load();
        } finally {
            jest.dontMock('vue');
            jest.dontMock('vue-i18n');
        }
    });

    return component;
}

function isOutOfTestScopeImportError(error: unknown): boolean {
    if (typeof error !== 'object' || error === null || !('message' in error)) {
        return false;
    }

    const { message } = error as { message: unknown };

    return typeof message === 'string' && message.includes('outside of the scope of the test code');
}

function createLazyMeteorStub(exportName: string, loader: (name: string) => MeteorComponent): MeteorComponent {
    let resolved: MeteorComponent | null = null;
    const target: MeteorComponent = {};
    const outOfScopeFallback: MeteorComponent = {
        name: exportName,
        render: () => null,
    };
    const proxyRef: { current?: MeteorComponent } = {};

    const resolve = (): MeteorComponent => {
        if (resolved === null) {
            try {
                resolved = loader(exportName);
            } catch (error) {
                // Async components un-awaited by a test can flush right after Jest leaves test scope
                // before autoUnmount destroys the wrapper; return an uncached no-op component so
                // teardown completes cleanly and later tests still load the real component.
                if (isOutOfTestScopeImportError(error)) {
                    return outOfScopeFallback;
                }

                throw error;
            }

            if (proxyRef.current) {
                realComponentToProxy.set(resolved, proxyRef.current);
            }
            Object.setPrototypeOf(target, Object.getPrototypeOf(resolved) as object | null);
            Object.defineProperties(target, Object.getOwnPropertyDescriptors(resolved));
        }

        return resolved;
    };

    const proxy: MeteorComponent = new Proxy(target, {
        get(_t, prop, receiver): unknown {
            return Reflect.get(resolve(), prop, receiver);
        },
        has(_t, prop) {
            return Reflect.has(resolve(), prop);
        },
        ownKeys() {
            return Reflect.ownKeys(resolve());
        },
        getOwnPropertyDescriptor(_t, prop) {
            const current = resolve();
            return Reflect.getOwnPropertyDescriptor(current === resolved ? target : current, prop);
        },
        getPrototypeOf() {
            return Reflect.getPrototypeOf(resolve());
        },
    });
    proxyRef.current = proxy;

    return proxy;
}

/**
 * Returns the lazy stub proxy that resolved `component`, so `findComponent(MtFoo)` matches
 * stubs registered by `@vue/test-utils` under the proxy identity.
 *
 * @private
 */
export function getLazyMeteorStubProxy(selector: unknown): MeteorComponent | undefined {
    if (typeof selector !== 'object' || selector === null) {
        return undefined;
    }

    return realComponentToProxy.get(selector as MeteorComponent);
}

/**
 * Builds lazy global stubs for Meteor components so specs only load the individual
 * `@shopware-ag/meteor-component-library` component chunks they actually mount.
 *
 * @private
 */
export default function createLazyMeteorStubs(
    loader: (exportName: string) => MeteorComponent = loadMeteorComponent,
): Record<string, MeteorComponent> {
    return Object.fromEntries(
        Object.entries(METEOR_STUB_EXPORTS).map(([tag, exportName]) => [tag, createLazyMeteorStub(exportName, loader)]),
    );
}
