/**
 * Helpers for the component tests, next to the `shopware` test double they drive,
 * so the mount steps and the shape of the interception payloads live in one place.
 * Import them from `shopware-test-utils`.
 */
import { vi } from 'vitest';
import { Shopware } from './shopware';

type Payload = Record<string, unknown>;
type Callback = (payload?: Payload) => unknown;

/**
 * Creates a component on its element and initializes it.
 * Unlike the real `ShopwareComponent`, the test double neither calls `init()` from its constructor
 * nor reads `data-component-options`, so the options are passed here.
 */
export function mount<T extends { init(): void }>(
    Component: new (el: HTMLElement, options?: Payload) => T,
    el: HTMLElement,
    options: Payload = {},
): T {
    const component = new Component(el, options);
    component.init();

    return component;
}

/**
 * The callback a component registered for an event with `Shopware.on()`.
 */
export function listener(eventName: string): Callback {
    const registration = Shopware.on.mock.calls.find(([name]) => name === eventName);

    if (!registration) {
        throw new Error(`No listener is registered for "${eventName}".`);
    }

    return registration[1] as Callback;
}

/**
 * Lets `interceptor` handle the interceptions of `eventName`, while other events pass unchanged.
 * Undo it with `resetInterceptions()`.
 */
export function intercept(eventName: string, interceptor: (payload: Payload) => Payload): void {
    Shopware.emitInterception.mockImplementation((name: string, payload: Payload) => (
        name === eventName ? interceptor(payload) : payload
    ));
}

/**
 * Cancels the interceptions of `eventName`, like an interceptor that takes the request over.
 */
export function cancelInterception(eventName: string): void {
    intercept(eventName, (payload) => ({ ...payload, cancel: true }));
}

/**
 * Pushes a task onto the interceptions of `eventName`, like an interceptor that finishes work first.
 * The task is created when the event is emitted, so a rejected one is not reported as unhandled before.
 */
export function addInterceptionTask(eventName: string, createTask: (payload: Payload) => Promise<unknown>): void {
    intercept(eventName, (payload) => {
        (payload.tasks as Promise<unknown>[]).push(createTask(payload));

        return payload;
    });
}

/**
 * Lets every interception pass unchanged again.
 */
export function resetInterceptions(): void {
    Shopware.emitInterception.mockImplementation((_name: string, payload: Payload) => payload);
}

/**
 * A promise that the test settles itself, to check what a component does while a task is pending.
 */
export function deferred<T = void>(): { promise: Promise<T>; resolve: (value: T) => void } {
    let resolve: (value: T) => void = () => {};
    const promise = new Promise<T>((settle) => {
        resolve = settle;
    });

    return { promise, resolve };
}

/**
 * Spies on `history.pushState()` and keeps the URL of the test page unchanged.
 */
export function spyOnPushState() {
    return vi.spyOn(window.history, 'pushState').mockImplementation(() => {});
}
