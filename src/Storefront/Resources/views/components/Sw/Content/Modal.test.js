import { afterEach, describe, expect, it, vi } from 'vitest';
// Import order is load-bearing: this module's side effect installs the `globalThis.ShopwareComponent`
// that the component below extends as a bare global while its own module is evaluated.
import 'shopware';
import Modal from './Modal';

describe('Sw:Content:Modal', () => {
    afterEach(() => {
        document.body.replaceChildren();
        vi.unstubAllGlobals();
    });

    it('stops loading its content when destroyed', () => {
        const fetchContent = vi.fn().mockResolvedValue({ text: async () => '<p>Content</p>' });
        vi.stubGlobal('fetch', fetchContent);
        const el = document.createElement('div');
        el.innerHTML = '<h5 class="sw-modal__title">Title</h5><div class="sw-modal__body">Initial</div>';
        document.body.append(el);

        // The `ShopwareComponent` test double does not call `init()` from its constructor.
        const component = new Modal(el, { ajaxUrl: '/widgets/content' });
        component.init();
        component.destroy();

        el.dispatchEvent(new Event('show.bs.modal'));
        el.dispatchEvent(new Event('shown.bs.modal'));

        expect(el.querySelector('.sw-modal__body').textContent).toBe('Initial');
        expect(fetchContent).not.toHaveBeenCalled();
    });

    it('can be destroyed without remote content', () => {
        const el = document.createElement('div');
        const component = new Modal(el, { ajaxUrl: null });
        component.init();

        expect(() => component.destroy()).not.toThrow();
    });
});
