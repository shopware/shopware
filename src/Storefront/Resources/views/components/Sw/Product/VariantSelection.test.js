import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest';
// Import order is load-bearing: the `shopware` mock installs `globalThis.Shopware`, and the real
// component module imported after it installs the `ShopwareComponent` the component below extends.
import { Shopware } from 'shopware';
import 'src/component-system/component';
import PageLoadingIndicatorUtil from 'src/utility/loading-indicator/page-loading-indicator.util';
import VariantSelection from './VariantSelection';

const switchUrl = '/detail/switch/parent?switched=color&options=%7B%22color%22%3A%22blue%22%2C%22material%22%3A%22cotton%22%7D';

describe('views/components/Sw/Product/VariantSelection', () => {
    let form;
    let component;
    let fetch;
    let createLoadingIndicator;
    let removeLoadingIndicator;
    let redirectToVariant;

    function selectBlue() {
        const switchedInput = form.querySelector('input[value="blue"]');
        switchedInput.checked = true;
        switchedInput.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function interceptPreChange(interceptor) {
        Shopware.emitInterception.mockImplementationOnce((_eventName, payload) => interceptor(payload));
    }

    beforeEach(() => {
        vi.clearAllMocks();

        form = document.createElement('form');
        form.innerHTML = `
            <input type="radio" name="color" value="red" id="red" checked>
            <input type="radio" name="color" value="blue" id="blue">
            <input type="radio" name="size" value="large" disabled>
            <select name="material">
                <option value="cotton" selected>Cotton</option>
                <option value="wool">Wool</option>
            </select>
        `;
        document.body.appendChild(form);

        window.focusHandler = {
            resumeFocusStatePersistent: vi.fn(),
            saveFocusStatePersistent: vi.fn(),
        };
        fetch = vi.fn().mockResolvedValue({
            json: vi.fn().mockResolvedValue({ url: '/detail/variant' }),
        });
        window.fetch = fetch;
        createLoadingIndicator = vi.spyOn(PageLoadingIndicatorUtil, 'create').mockImplementation(() => {});
        removeLoadingIndicator = vi.spyOn(PageLoadingIndicatorUtil, 'remove').mockImplementation(() => {});

        component = new VariantSelection(form, {
            url: '/detail/switch/parent',
            productId: 'variant-red',
            focusHandlerKey: 'product-variant-selection',
        });
        redirectToVariant = vi.spyOn(component, 'redirectToVariant').mockImplementation(() => {});
    });

    afterEach(() => {
        component.destroy();
        document.body.innerHTML = '';
        window.focusHandler = undefined;
        window.fetch = undefined;
        vi.restoreAllMocks();
    });

    test('serializes checked and selected controls while ignoring disabled controls', () => {
        expect(component.serialize()).toEqual({
            color: 'red',
            material: 'cotton',
        });
        expect(window.focusHandler.resumeFocusStatePersistent).toHaveBeenCalledWith('product-variant-selection');
    });

    test('switches the variant with the current selections and preserves focus', async () => {
        selectBlue();

        await vi.waitFor(() => expect(redirectToVariant).toHaveBeenCalledWith('/detail/variant'));
        expect(window.focusHandler.saveFocusStatePersistent).toHaveBeenCalledWith(
            'product-variant-selection',
            '[id="blue"]',
        );
        expect(fetch).toHaveBeenCalledWith(switchUrl, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
        expect(createLoadingIndicator).toHaveBeenCalled();
    });

    test('reports the switch with the product and the target variant before navigating', async () => {
        const selection = { color: 'blue', material: 'cotton' };

        selectBlue();

        await vi.waitFor(() => expect(redirectToVariant).toHaveBeenCalled());
        expect(Shopware.emitCancelableInterception).toHaveBeenCalledWith('VariantSelection:PreChange', {
            productId: 'variant-red',
            switched: 'color',
            options: selection,
            url: '/detail/variant',
        });
        expect(Shopware.emit).toHaveBeenCalledWith('VariantSelection:Change', {
            productId: 'variant-red',
            switched: 'color',
            options: selection,
            url: '/detail/variant',
        });
    });

    test('navigates to the url an interceptor sets', async () => {
        interceptPreChange((data) => ({ ...data, url: '/detail/variant?plan=monthly' }));

        selectBlue();

        await vi.waitFor(() => expect(redirectToVariant).toHaveBeenCalledWith('/detail/variant?plan=monthly'));
    });

    test('leaves the navigation to an interceptor that cancels it', async () => {
        const error = vi.spyOn(console, 'error');
        interceptPreChange((data) => ({ ...data, cancel: true }));

        selectBlue();

        await vi.waitFor(() => expect(removeLoadingIndicator).toHaveBeenCalled());
        expect(redirectToVariant).not.toHaveBeenCalled();
        expect(Shopware.emit).not.toHaveBeenCalledWith('VariantSelection:Change', expect.anything());
        expect(error).not.toHaveBeenCalled();
    });

    test('waits for the tasks of the interceptors before navigating', async () => {
        let finishTask;
        interceptPreChange((data) => {
            data.tasks.push(new Promise((resolve) => {
                finishTask = resolve;
            }));

            return data;
        });

        selectBlue();
        await vi.waitFor(() => expect(finishTask).toBeTypeOf('function'));

        expect(redirectToVariant).not.toHaveBeenCalled();
        expect(Shopware.emit).not.toHaveBeenCalledWith('VariantSelection:Change', expect.anything());

        finishTask();

        await vi.waitFor(() => expect(redirectToVariant).toHaveBeenCalledWith('/detail/variant'));
    });

    test('removes the loading indicator without navigating when a task of the interceptors fails', async () => {
        const error = vi.spyOn(console, 'error').mockImplementation(() => {});
        interceptPreChange((data) => {
            data.tasks.push(Promise.reject(new Error('plan unavailable')));

            return data;
        });

        selectBlue();

        await vi.waitFor(() => expect(removeLoadingIndicator).toHaveBeenCalled());
        expect(error).toHaveBeenCalled();
        expect(redirectToVariant).not.toHaveBeenCalled();
        expect(Shopware.emit).not.toHaveBeenCalledWith('VariantSelection:Change', expect.anything());
    });

    test('removes the loading indicator when the switch fails', async () => {
        vi.spyOn(console, 'error').mockImplementation(() => {});
        fetch.mockRejectedValueOnce(new Error('offline'));

        selectBlue();

        await vi.waitFor(() => expect(removeLoadingIndicator).toHaveBeenCalled());
        expect(redirectToVariant).not.toHaveBeenCalled();
    });

    test('removes the change listener when destroyed', () => {
        component.destroy();

        form.querySelector('input[value="blue"]').dispatchEvent(new Event('change', { bubbles: true }));

        expect(fetch).not.toHaveBeenCalled();
    });
});
