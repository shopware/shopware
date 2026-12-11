import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import ShopwareComponent from './component';
import { Shopware } from './shopware';

class LifecycleTestComponent extends ShopwareComponent {
    public static initCount = 0;

    public static destroyCount = 0;

    init(): void {
        LifecycleTestComponent.initCount += 1;
    }

    destroy(): void {
        LifecycleTestComponent.destroyCount += 1;
    }

    ping(value: string): string {
        return value;
    }
}

describe('Shopware runtime component lifecycle', () => {
    afterEach(() => {
        vi.restoreAllMocks();
    });

    beforeEach(() => {
        document.body.innerHTML = '';
        LifecycleTestComponent.initCount = 0;
        LifecycleTestComponent.destroyCount = 0;

        const mutableShopware = Shopware as unknown as {
            componentRegistry: Map<string, typeof ShopwareComponent | null>;
            instanceRegistry: unknown[];
            interceptionRegistry: Map<string, unknown[]>;
            instanceIndexByElement: WeakMap<Node, Map<string, ShopwareComponent>>;
        };

        mutableShopware.componentRegistry = new Map();
        mutableShopware.instanceRegistry = [];
        mutableShopware.interceptionRegistry = new Map();
        mutableShopware.instanceIndexByElement = new WeakMap();
    });

    it('prevents duplicate initialization on the same element', () => {
        const componentName = 'Sw:Lifecycle:Duplicate';
        const element = document.createElement('div');

        const first = Shopware.initializeComponentOnElement(componentName, LifecycleTestComponent, element);
        const second = Shopware.initializeComponentOnElement(componentName, LifecycleTestComponent, element);

        expect(first).toBe(second);
        expect(LifecycleTestComponent.initCount).toBe(1);
        expect(Shopware.getComponentInstances(componentName)).toHaveLength(1);
    });

    it('initializes and destroys nested components recursively', async () => {
        const componentName = 'Sw:Lifecycle:Nested';
        const root = document.createElement('div');
        root.setAttribute('data-component', componentName);
        const child = document.createElement('div');
        child.setAttribute('data-component', componentName);
        root.appendChild(child);

        const host = document.createElement('div');
        host.appendChild(root);

        const mutableShopware = Shopware as unknown as {
            componentRegistry: Map<string, typeof ShopwareComponent>;
            handleAddedNodes(nodes: NodeList): Promise<void>;
            handleRemovedNodes(nodes: NodeList): void;
        };

        mutableShopware.componentRegistry.set(componentName, LifecycleTestComponent);
        await mutableShopware.handleAddedNodes(host.childNodes);

        expect(Shopware.getComponentInstances(componentName)).toHaveLength(2);

        mutableShopware.handleRemovedNodes(host.childNodes);
        expect(LifecycleTestComponent.destroyCount).toBe(2);
        expect(Shopware.getComponentInstances(componentName)).toHaveLength(0);
    });

    it('destroys all component instances attached to the same removed node', () => {
        const node = document.createElement('div');
        Shopware.initializeComponentOnElement('Sw:Lifecycle:One', LifecycleTestComponent, node);
        Shopware.initializeComponentOnElement('Sw:Lifecycle:Two', LifecycleTestComponent, node);

        const host = document.createElement('div');
        host.appendChild(node);

        const mutableShopware = Shopware as unknown as {
            handleRemovedNodes(nodes: NodeList): void;
        };
        mutableShopware.handleRemovedNodes(host.childNodes);

        expect(LifecycleTestComponent.destroyCount).toBe(2);
        expect(Shopware.getComponentInstances('Sw:Lifecycle:One')).toHaveLength(0);
        expect(Shopware.getComponentInstances('Sw:Lifecycle:Two')).toHaveLength(0);
    });

    it('clears indexed lookups after node removal', () => {
        const componentName = 'Sw:Lifecycle:IndexedLookup';
        const node = document.createElement('div');
        const host = document.createElement('div');
        host.appendChild(node);

        const instance = Shopware.initializeComponentOnElement(componentName, LifecycleTestComponent, node);
        expect(instance).toBeDefined();
        expect(Shopware.getComponentInstanceByElement(componentName, node)).toBe(instance);

        const mutableShopware = Shopware as unknown as {
            handleRemovedNodes(nodes: NodeList): void;
        };
        mutableShopware.handleRemovedNodes(host.childNodes);

        expect(Shopware.getComponentInstanceByElement(componentName, node)).toBeUndefined();
    });

    it('returns undefined and logs errors when component import fails', async () => {
        const errorSpy = vi.spyOn(console, 'error').mockImplementation(() => {});

        const component = await Shopware.getComponent('non-existing-component-specifier');

        expect(component).toBeUndefined();
        expect(errorSpy).toHaveBeenCalledOnce();
    });

    it('caches failed component imports to avoid repeated retries', async () => {
        const errorSpy = vi.spyOn(console, 'error').mockImplementation(() => {});

        const firstResult = await Shopware.getComponent('non-existing-component-specifier');
        const secondResult = await Shopware.getComponent('non-existing-component-specifier');

        expect(firstResult).toBeUndefined();
        expect(secondResult).toBeUndefined();
        expect(errorSpy).toHaveBeenCalledOnce();
    });

    it('allows cross-origin component imports resolved from import maps', async () => {
        const importMapScript = document.createElement('script');
        importMapScript.type = 'importmap';
        importMapScript.textContent = JSON.stringify({
            imports: {
                'Sw:FromCdn': 'https://cdn.example.com/component-from-cdn.js',
            },
        });
        document.body.appendChild(importMapScript);

        const errorSpy = vi.spyOn(console, 'error').mockImplementation(() => {});
        const component = await Shopware.getComponent('Sw:FromCdn');

        expect(component).toBeUndefined();
        expect(errorSpy).toHaveBeenCalledOnce();
        expect(errorSpy.mock.calls[0]?.[0]).toBe('Failed to import component Sw:FromCdn:');
    });

    it('tries to import cross-origin component specifiers directly', async () => {
        const errorSpy = vi.spyOn(console, 'error').mockImplementation(() => {});
        const component = await Shopware.getComponent('https://evil.example/blocked-component.js');

        expect(component).toBeUndefined();
        expect(errorSpy).toHaveBeenCalledOnce();
        expect(errorSpy.mock.calls[0]?.[0]).toBe('Failed to import component https://evil.example/blocked-component.js:');
    });

    it('tries to import unsafe-protocol component specifiers directly', async () => {
        const errorSpy = vi.spyOn(console, 'error').mockImplementation(() => {});
        const component = await Shopware.getComponent('javascript:alert(1)');

        expect(component).toBeUndefined();
        expect(errorSpy).toHaveBeenCalledOnce();
        expect(errorSpy.mock.calls[0]?.[0]).toBe('Failed to import component javascript:alert(1):');
    });

    it('allows same-origin import-map URLs and only fails on missing module', async () => {
        const importMapScript = document.createElement('script');
        importMapScript.type = 'importmap';
        importMapScript.textContent = JSON.stringify({
            imports: {
                'Sw:Local': `${window.location.origin}/does-not-exist-component.js`,
            },
        });
        document.body.appendChild(importMapScript);

        const errorSpy = vi.spyOn(console, 'error').mockImplementation(() => {});
        const component = await Shopware.getComponent('Sw:Local');

        expect(component).toBeUndefined();
        expect(errorSpy).toHaveBeenCalledOnce();
        expect(errorSpy.mock.calls[0]?.[0]).toBe('Failed to import component Sw:Local:');
    });

    it('allows loopback Vite /@fs/ component URLs in dev-server mode', async () => {
        const importMapScript = document.createElement('script');
        importMapScript.type = 'importmap';
        importMapScript.textContent = JSON.stringify({
            imports: {
                'Sw:DevFs': 'http://localhost:5175/@fs/var/www/html/src/Storefront/Resources/views/components/Sw/Custom/Test.js',
            },
        });
        document.body.appendChild(importMapScript);

        const errorSpy = vi.spyOn(console, 'error').mockImplementation(() => {});
        const component = await Shopware.getComponent('Sw:DevFs');

        expect(component).toBeUndefined();
        expect(errorSpy).toHaveBeenCalledOnce();
        expect(errorSpy.mock.calls[0]?.[0]).toBe('Failed to import component Sw:DevFs:');
    });

    it('runs interceptors in descending priority order', () => {
        Shopware.intercept('runtime:interceptor', (payload) => ({ ...payload, order: 'low' }), 1);
        Shopware.intercept('runtime:interceptor', (payload) => ({ ...payload, order: 'high' }), 20);

        const result = Shopware.emitInterception('runtime:interceptor', { order: 'initial' });

        expect(result).toEqual({ order: 'low' });
    });

    it('removes only the given interceptor', () => {
        const removed = (payload: Record<string, unknown>) => ({ ...payload, order: 'removed' });
        Shopware.intercept('runtime:interceptor', (payload) => ({ ...payload, order: 'kept' }), 1);
        Shopware.intercept('runtime:interceptor', removed, 20);

        Shopware.removeInterceptor('runtime:interceptor', removed);

        expect(Shopware.emitInterception('runtime:interceptor', { order: 'initial' })).toEqual({ order: 'kept' });
    });

    it('stops intercepting once the last interceptor is removed', () => {
        const interceptor = (payload: Record<string, unknown>) => ({ ...payload, order: 'intercepted' });
        Shopware.intercept('runtime:interceptor', interceptor);

        Shopware.removeInterceptor('runtime:interceptor', interceptor);
        Shopware.removeInterceptor('runtime:unknown', interceptor);

        expect(Shopware.emitInterception('runtime:interceptor', { order: 'initial' })).toEqual({ order: 'initial' });
    });

    // A plain JavaScript interceptor that changes the data in place often forgets `return data`.
    // The next interceptor and the emitting component then received undefined and threw.
    it('keeps the data when an interceptor forgets to return it', () => {
        const forgetful = ((payload: Record<string, unknown>) => {
            payload.first = 'in place';
        }) as unknown as (payload: Record<string, unknown>) => Record<string, unknown>;
        Shopware.intercept('runtime:interceptor', forgetful, 20);
        Shopware.intercept('runtime:interceptor', (payload) => ({ ...payload, second: 'returned' }), 1);

        expect(Shopware.emitInterception('runtime:interceptor', { order: 'initial' })).toEqual({
            order: 'initial',
            first: 'in place',
            second: 'returned',
        });
    });

    it('emits a cancelable interception with cancel and tasks', () => {
        const interceptor = vi.fn((payload: Record<string, unknown>) => payload);
        Shopware.intercept('runtime:interceptor', interceptor);

        const result = Shopware.emitCancelableInterception('runtime:interceptor', { productId: 'product' });

        expect(interceptor).toHaveBeenCalledWith({ productId: 'product', cancel: false, tasks: [] });
        expect(result).toEqual({ productId: 'product', cancel: false, tasks: [] });
    });

    it('returns null when an interceptor cancels the interception', () => {
        Shopware.intercept('runtime:interceptor', (payload) => ({ ...payload, cancel: true }));

        expect(Shopware.emitCancelableInterception('runtime:interceptor', { productId: 'product' })).toBeNull();
    });

    it('keeps the tasks of an interceptor that forgets to return the data', () => {
        const task = Promise.resolve();
        const forgetful = ((payload: { tasks: Promise<unknown>[] }) => {
            payload.tasks.push(task);
        }) as unknown as (payload: Record<string, unknown>) => Record<string, unknown>;
        Shopware.intercept('runtime:interceptor', forgetful);

        expect(Shopware.emitCancelableInterception('runtime:interceptor', { productId: 'product' })?.tasks).toEqual([task]);
    });

    // The emitting component reads the request after the tasks, so a task must still be able to change it.
    it('returns the data object that the tasks of the interceptors change', async () => {
        let interceptedData: Record<string, unknown> | undefined;
        Shopware.intercept('runtime:interceptor', (payload) => {
            interceptedData = payload;
            (payload.tasks as Promise<unknown>[]).push(Promise.resolve().then(() => {
                payload.requestUrl = '/changed';
            }));

            return payload;
        });

        const result = Shopware.emitCancelableInterception('runtime:interceptor', { requestUrl: '/original' });
        await Promise.all((result?.tasks ?? []) as Promise<unknown>[]);

        expect(result).toBe(interceptedData);
        expect(result?.requestUrl).toBe('/changed');
    });

    it('resolves an awaited cancelable interception once the tasks of the interceptors changed the data', async () => {
        let finishTask = (): void => {};
        Shopware.intercept('runtime:interceptor', (payload) => {
            (payload.tasks as Promise<unknown>[]).push(new Promise<void>((resolve) => {
                finishTask = resolve;
            }).then(() => {
                payload.requestUrl = '/changed';
            }));

            return payload;
        });
        const resolved = vi.fn();

        const result = Shopware.awaitCancelableInterception('runtime:interceptor', { requestUrl: '/original' }).then(resolved);
        await Promise.resolve();

        expect(resolved).not.toHaveBeenCalled();

        finishTask();
        await result;

        expect(resolved).toHaveBeenCalledWith(expect.objectContaining({ requestUrl: '/changed' }));
    });

    it('resolves an awaited cancelable interception with null when an interceptor cancels it', async () => {
        Shopware.intercept('runtime:interceptor', (payload) => ({ ...payload, cancel: true }));

        await expect(Shopware.awaitCancelableInterception('runtime:interceptor', { productId: 'product' })).resolves.toBeNull();
    });

    it('rejects an awaited cancelable interception when a task fails', async () => {
        const failure = new Error('task failed');
        Shopware.intercept('runtime:interceptor', (payload) => {
            (payload.tasks as Promise<unknown>[]).push(Promise.reject(failure));

            return payload;
        });

        await expect(Shopware.awaitCancelableInterception('runtime:interceptor', { productId: 'product' })).rejects.toBe(failure);
    });

    it('rejects an awaited cancelable interception whose tasks an interceptor replaced instead of pushing onto them', async () => {
        Shopware.intercept('runtime:interceptor', (payload) => ({ ...payload, tasks: Promise.resolve() }));

        await expect(Shopware.awaitCancelableInterception('runtime:interceptor', { productId: 'product' })).rejects.toThrow(TypeError);
    });

    it('emits queued events asynchronously', async () => {
        const listener = vi.fn();
        Shopware.on('runtime:queued', listener);

        Shopware.emitQueued('runtime:queued', 'payload');
        expect(listener).not.toHaveBeenCalled();

        await Promise.resolve();

        expect(listener).toHaveBeenCalledOnce();
        expect(listener).toHaveBeenCalledWith('payload');
    });

    it('safely ignores callMethod invocations for missing methods', () => {
        const componentName = 'Sw:Lifecycle:Methods';
        const element = document.createElement('div');
        Shopware.initializeComponentOnElement(componentName, LifecycleTestComponent, element);

        expect(() => Shopware.callMethod(componentName, 'doesNotExist', 'value')).not.toThrow();
        expect(() => Shopware.callMethod(componentName, 'ping', 'pong')).not.toThrow();
    });

    it('does not register observers and listeners on repeated construction', () => {
        const addEventListenerSpy = vi.spyOn(document, 'addEventListener');
        const observeSpy = vi.spyOn(MutationObserver.prototype, 'observe');
        const shopwareConstructor = Shopware.constructor as { new (): unknown };

        const first = new shopwareConstructor();
        const second = new shopwareConstructor();

        expect(first).toBe(Shopware);
        expect(second).toBe(Shopware);
        expect(addEventListenerSpy).not.toHaveBeenCalled();
        expect(observeSpy).not.toHaveBeenCalled();
    });

    it('disconnect clears observers, listeners, registries, and instances', () => {
        const observerDisconnectSpy = vi.spyOn(MutationObserver.prototype, 'disconnect');
        const removeEventListenerSpy = vi.spyOn(document, 'removeEventListener');
        const emitterListener = vi.fn();
        const node = document.createElement('div');

        Shopware.on('runtime:event', emitterListener);
        Shopware.intercept('runtime:interceptor', (payload) => ({ ...payload, order: 'intercepted' }), 10);
        Shopware.initializeComponentOnElement('Sw:Lifecycle:Disconnect', LifecycleTestComponent, node);

        Shopware.disconnect();

        expect(observerDisconnectSpy).toHaveBeenCalledOnce();
        expect(removeEventListenerSpy).toHaveBeenCalledWith('DOMContentLoaded', expect.any(Function));
        expect(LifecycleTestComponent.destroyCount).toBe(1);
        expect(Shopware.getComponentInstances('Sw:Lifecycle:Disconnect')).toHaveLength(0);
        expect(Shopware.emitInterception('runtime:interceptor', { order: 'initial' })).toEqual({ order: 'initial' });

        Shopware.emit('runtime:event');
        expect(emitterListener).not.toHaveBeenCalled();
    });
});
