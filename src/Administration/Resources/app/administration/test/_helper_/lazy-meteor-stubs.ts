/**
 * @sw-package framework
 * @private
 */

import fs from 'node:fs';
import path from 'node:path';
import type * as MeteorLibrary from '@shopware-ag/meteor-component-library';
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
} as const satisfies Record<string, keyof typeof MeteorLibrary>;

type MeteorComponent = Record<string, unknown>;

interface LazyMeteorStubOptions {
    registerGlobal?: boolean;
}

const realComponentToProxy = new WeakMap<MeteorComponent, MeteorComponent>();
const postResetModuleCache = new Map<string, { exports: unknown }>();

let meteorCommonDir: string | null = null;

function getMeteorCommonDir(): string {
    if (meteorCommonDir === null) {
        meteorCommonDir = path.dirname(require.resolve('@shopware-ag/meteor-component-library'));
    }

    return meteorCommonDir;
}

function loadMeteorChunkWithSetupVue(filePath: string): unknown {
    const resolvedPath = path.resolve(filePath);
    const cached = postResetModuleCache.get(resolvedPath);
    if (cached) {
        return cached.exports;
    }

    const moduleRecord: { exports: unknown } = { exports: {} };
    postResetModuleCache.set(resolvedPath, moduleRecord);

    const dirName = path.dirname(resolvedPath);
    const localRequire = (specifier: string): unknown => {
        if (specifier === 'vue') {
            return setupVue;
        }

        if (specifier === 'vue-i18n') {
            return setupVueI18n;
        }

        if (specifier.endsWith('.css')) {
            return {};
        }

        if (specifier.startsWith('./') || specifier.startsWith('../')) {
            return loadMeteorChunkWithSetupVue(path.resolve(dirName, specifier));
        }

        return jest.requireActual<Record<string, unknown>>(specifier);
    };

    try {
        // Meteor's CJS chunks retain side-effect CSS `import '...css';` statements that Jest's
        // transformer normally rewrites to `styleMock.js`. Strip them before CJS evaluation.
        const source = fs.readFileSync(resolvedPath, 'utf8').replace(/^\s*import\s+['"][^'"]+\.css['"];?\s*$/gm, '');
        // Meteor dist/common chunks are otherwise plain CJS. Evaluating them in the active JSDOM realm
        // binds them to setupVue/setupVueI18n and shares internal Symbol() provide/inject chunks across
        // sibling stubs without nesting jest.isolateModules() or mutating spec-level mocks.
        // eslint-disable-next-line @typescript-eslint/no-implied-eval -- Evaluates prebuilt local Meteor CJS chunk in the active JSDOM realm.
        const evaluator = new Function('exports', 'require', 'module', '__filename', '__dirname', source) as (
            exports: unknown,
            require: (specifier: string) => unknown,
            module: { exports: unknown },
            filename: string,
            dirname: string,
        ) => void;

        evaluator(moduleRecord.exports, localRequire, moduleRecord, resolvedPath, dirName);
    } catch (error) {
        postResetModuleCache.delete(resolvedPath);
        throw error;
    }

    return moduleRecord.exports;
}

function loadMeteorComponent(exportName: string): MeteorComponent {
    const commonDir = getMeteorCommonDir();
    const standaloneChunk = path.join(commonDir, `${exportName}.js`);
    const hasStandaloneChunk = fs.existsSync(standaloneChunk);

    // If a spec called `jest.resetModules()` or is inside `jest.isolateModules()`, loading Meteor into
    // the reset registry would bind it to a second copy of Vue whose `currentRenderingInstance` differs
    // from `@vue/test-utils`'s Vue instance.
    if (jest.requireActual<typeof setupVue>('vue') === setupVue) {
        if (hasStandaloneChunk) {
            return jest.requireActual<MeteorComponent>(standaloneChunk);
        }

        const library = jest.requireActual<Record<string, MeteorComponent>>('@shopware-ag/meteor-component-library');

        return library[exportName];
    }

    if (hasStandaloneChunk) {
        return loadMeteorChunkWithSetupVue(standaloneChunk) as MeteorComponent;
    }

    const library = loadMeteorChunkWithSetupVue(path.join(commonDir, 'index.js')) as Record<string, MeteorComponent>;

    return library[exportName];
}

function isOutOfTestScopeImportError(error: unknown): boolean {
    if (typeof error !== 'object' || error === null || !('message' in error)) {
        return false;
    }

    const { message } = error as { message: unknown };

    return typeof message === 'string' && message.includes('outside of the scope of the test code');
}

function createLazyMeteorStub(
    exportName: string,
    loader: (name: string) => MeteorComponent,
    registerGlobal: boolean,
): MeteorComponent {
    let resolved: MeteorComponent | null = null;
    const target: MeteorComponent = {};
    const outOfScopeFallback: MeteorComponent = {
        name: exportName,
        render: () => null,
    };
    const proxyRef: { current?: MeteorComponent } = {};

    const resolve = (): MeteorComponent => {
        if (resolved === null) {
            let component: MeteorComponent;

            try {
                component = loader(exportName);
            } catch (error) {
                // Async components un-awaited by a test can flush right after Jest leaves test scope
                // before autoUnmount destroys the wrapper; return an uncached no-op component so
                // teardown completes cleanly and later tests still load the real component.
                if (isOutOfTestScopeImportError(error)) {
                    return outOfScopeFallback;
                }

                throw error;
            }

            if (typeof component !== 'object' || component === null) {
                throw new Error(`Lazy Meteor stub "${exportName}" resolved to an invalid component (${typeof component}).`);
            }

            resolved = component;

            if (registerGlobal && proxyRef.current) {
                realComponentToProxy.set(resolved, proxyRef.current);
            }
            Object.setPrototypeOf(target, Object.getPrototypeOf(resolved) as object | null);
            Object.defineProperties(target, Object.getOwnPropertyDescriptors(resolved));
        }

        return resolved;
    };

    const proxy: MeteorComponent = new Proxy(target, {
        get(_t, prop, receiver): unknown {
            const current = resolve();
            return Reflect.get(current, prop, receiver === proxy ? current : receiver);
        },
        set(_t, prop, value, receiver) {
            const current = resolve();
            const result = Reflect.set(current, prop, value, receiver === proxy ? current : receiver);

            if (result && current === resolved) {
                Reflect.set(target, prop, value);
            }

            return result;
        },
        has(_t, prop) {
            return Reflect.has(resolve(), prop);
        },
        ownKeys() {
            return Reflect.ownKeys(resolve());
        },
        getOwnPropertyDescriptor(_t, prop) {
            const current = resolve();
            const descriptor = Reflect.getOwnPropertyDescriptor(current, prop);

            if (current === resolved) {
                if (descriptor === undefined) {
                    Reflect.deleteProperty(target, prop);
                } else if (!descriptor.configurable) {
                    Reflect.defineProperty(target, prop, descriptor);
                }
            }

            return descriptor;
        },
        defineProperty(_t, prop, descriptor) {
            const current = resolve();
            const result = Reflect.defineProperty(current, prop, descriptor);

            if (result && current === resolved) {
                Reflect.defineProperty(target, prop, descriptor);
            }

            return result;
        },
        deleteProperty(_t, prop) {
            const current = resolve();
            const result = Reflect.deleteProperty(current, prop);

            if (result && current === resolved) {
                Reflect.deleteProperty(target, prop);
            }

            return result;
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
    options: LazyMeteorStubOptions = {},
): Record<string, MeteorComponent> {
    const registerGlobal = options.registerGlobal ?? false;

    return Object.fromEntries(
        Object.entries(METEOR_STUB_EXPORTS).map(([tag, exportName]) => [
            tag,
            createLazyMeteorStub(exportName, loader, registerGlobal),
        ]),
    );
}
