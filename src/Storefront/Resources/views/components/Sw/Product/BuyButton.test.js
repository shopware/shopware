import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { Shopware } from 'shopware';
import {
    addInterceptionTask,
    cancelInterception,
    deferred,
    listener,
    mount,
    resetInterceptions,
} from 'shopware-test-utils';
import BuyButton from './BuyButton';

const formMarkup = `
    <form id="product-buy-form-1" action="/checkout/line-item/add" data-component="Sw:Product:BuyButton">
        <input type="hidden" name="redirectTo" value="frontend.detail.page">
        <input type="hidden" name="lineItems[1][id]" value="1">
        <input type="hidden" name="lineItems[1][quantity]" value="2" data-quantity-fallback="true">
        <button type="submit">Add to cart</button>
    </form>
`;

const selectorMarkup = '<input type="number" name="lineItems[1][quantity]" value="5" form="product-buy-form-1">';

function createComponent() {
    return mount(BuyButton, document.getElementById('product-buy-form-1'), { productId: '1' });
}

function fallback() {
    return document.querySelector('[data-quantity-fallback="true"]');
}

function submit() {
    document.getElementById('product-buy-form-1').dispatchEvent(new Event('submit', { cancelable: true }));
}

/** The submit waits for the pre-submit interception, so the cart opens after the current task. */
async function submitted() {
    await vi.waitFor(() => expect(window.PluginManager.callPluginMethod).toHaveBeenCalled());
}

describe('Sw:Product:BuyButton', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        window.PluginManager = { callPluginMethod: vi.fn() };
    });

    afterEach(() => {
        resetInterceptions();
        vi.restoreAllMocks();
        document.body.innerHTML = '';
    });

    it('keeps the minimum purchase fallback when no quantity selector is linked', () => {
        document.body.innerHTML = formMarkup;
        const component = createComponent();

        expect(fallback().disabled).toBe(false);
        component.destroy();
    });

    it('disables the fallback when a quantity selector before the form is linked to it', () => {
        document.body.innerHTML = selectorMarkup + formMarkup;
        const component = createComponent();

        expect(fallback().disabled).toBe(true);
        component.destroy();
    });

    it('disables the fallback when a quantity selector after the form is linked to it', () => {
        document.body.innerHTML = formMarkup + selectorMarkup;
        const component = createComponent();

        expect(fallback().disabled).toBe(true);
        component.destroy();
    });

    it('opens the off-canvas cart on submit and stops after destroy', async () => {
        document.body.innerHTML = formMarkup;
        const component = createComponent();

        submit();
        await submitted();

        component.destroy();
        submit();
        await Promise.resolve();

        expect(window.PluginManager.callPluginMethod).toHaveBeenCalledTimes(1);
    });

    it('passes the product and its form to the pre-submit interception', async () => {
        document.body.innerHTML = formMarkup;
        const component = createComponent();

        submit();
        await submitted();

        expect(Shopware.awaitCancelableInterception).toHaveBeenCalledWith('BuyButton:PreSubmit', expect.objectContaining({
            productId: '1',
            form: document.getElementById('product-buy-form-1'),
            requestUrl: '/checkout/line-item/add',
        }));
        component.destroy();
    });

    it('stops the submit when an interceptor cancels it', async () => {
        const error = vi.spyOn(console, 'error');
        document.body.innerHTML = formMarkup;
        const component = createComponent();
        cancelInterception('BuyButton:PreSubmit');

        submit();
        await vi.waitFor(() => expect(component.isSubmitting).toBe(false));

        // A submit that fails submits nothing either, so the test also has to see that nothing failed.
        expect(error).not.toHaveBeenCalled();
        expect(Shopware.emit).not.toHaveBeenCalledWith('BuyButton:Submit', expect.anything());
        expect(window.PluginManager.callPluginMethod).not.toHaveBeenCalled();
        component.destroy();
    });

    it('reports the submit together with the product and its request', async () => {
        document.body.innerHTML = formMarkup;
        const component = createComponent();
        const formData = new FormData();
        Shopware.serializeForm.mockReturnValueOnce(formData);

        submit();
        await submitted();

        expect(Shopware.emit).toHaveBeenCalledWith('BuyButton:Submit', {
            productId: '1',
            form: document.getElementById('product-buy-form-1'),
            requestUrl: '/checkout/line-item/add',
            formData,
        });
        expect(window.PluginManager.callPluginMethod).toHaveBeenCalledWith('OffCanvasCart', 'openOffCanvas', '/checkout/line-item/add', formData);
        component.destroy();
    });

    it('waits for the pre-submit tasks and sends what they changed', async () => {
        document.body.innerHTML = formMarkup;
        const component = createComponent();
        const formData = new FormData();
        Shopware.serializeForm.mockReturnValueOnce(formData);
        const task = deferred();
        addInterceptionTask('BuyButton:PreSubmit', (payload) => task.promise.then(() => {
            payload.formData.set('configurationId', 'c1');
        }));

        submit();
        // A second click while the tasks run must not add the product twice.
        submit();
        await Promise.resolve();

        expect(window.PluginManager.callPluginMethod).not.toHaveBeenCalled();

        task.resolve();

        await submitted();
        expect(window.PluginManager.callPluginMethod).toHaveBeenCalledOnce();
        expect(formData.get('configurationId')).toBe('c1');
        expect(Shopware.emitInterception).toHaveBeenCalledOnce();
        component.destroy();
    });

    it('does not add the product when a pre-submit task fails', async () => {
        document.body.innerHTML = formMarkup;
        const component = createComponent();
        const error = vi.spyOn(console, 'error').mockImplementation(() => {});
        addInterceptionTask('BuyButton:PreSubmit', () => Promise.reject(new Error('configuration invalid')));

        submit();

        await vi.waitFor(() => expect(error).toHaveBeenCalled());
        expect(Shopware.emit).not.toHaveBeenCalledWith('BuyButton:Submit', expect.anything());
        expect(window.PluginManager.callPluginMethod).not.toHaveBeenCalled();

        resetInterceptions();
        submit();

        await submitted();
        expect(window.PluginManager.callPluginMethod).toHaveBeenCalledOnce();
        component.destroy();
    });

    it('leaves an error of the submit itself to the caller instead of reporting a failed pre-submit task', async () => {
        document.body.innerHTML = formMarkup;
        const component = createComponent();
        const error = vi.spyOn(console, 'error').mockImplementation(() => {});
        const failure = new Error('cart unavailable');
        window.PluginManager.callPluginMethod.mockImplementation(() => {
            throw failure;
        });

        await expect(component.onFormSubmit(new Event('submit', { cancelable: true }))).rejects.toBe(failure);

        expect(error).not.toHaveBeenCalled();
        expect(component.isSubmitting).toBe(false);
        component.destroy();
    });

    it('hides and blocks the buy action of its product while it is disabled', async () => {
        document.body.innerHTML = formMarkup;
        const component = createComponent();
        const form = document.getElementById('product-buy-form-1');

        listener('BuyButton:Disable')({ productId: '1' });
        submit();
        await Promise.resolve();

        expect(form.classList.contains('d-none')).toBe(true);
        expect(window.PluginManager.callPluginMethod).not.toHaveBeenCalled();

        listener('BuyButton:Enable')({ productId: '1' });
        submit();
        await submitted();

        expect(form.classList.contains('d-none')).toBe(false);
        expect(window.PluginManager.callPluginMethod).toHaveBeenCalledTimes(1);
        component.destroy();
    });

    it('ignores disabling another product', async () => {
        document.body.innerHTML = formMarkup;
        const component = createComponent();

        listener('BuyButton:Disable')({ productId: '2' });
        submit();
        await submitted();

        expect(document.getElementById('product-buy-form-1').classList.contains('d-none')).toBe(false);
        component.destroy();
    });

    it('stops listening to the product events after destroy', () => {
        document.body.innerHTML = formMarkup;
        const component = createComponent();
        const onDisable = listener('BuyButton:Disable');
        const onEnable = listener('BuyButton:Enable');

        component.destroy();

        expect(Shopware.off).toHaveBeenCalledWith('BuyButton:Disable', onDisable);
        expect(Shopware.off).toHaveBeenCalledWith('BuyButton:Enable', onEnable);
    });
});
