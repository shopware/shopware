/**
 * @sw-package framework
 */

import { mount } from '@vue/test-utils';

async function createWrapper(propsData = {}) {
    return mount(await wrapTestComponent('sw-label', { sync: true }), {
        global: {
            stubs: {
                'sw-color-badge': true,
            },
        },
        props: propsData,
    });
}

describe('src/app/component/base/sw-label', () => {
    it('should be dismissable', async () => {
        const wrapper = await createWrapper({
            dismissable: true,
            onDismiss: () => {},
        });

        expect(wrapper.find('.sw-label__dismiss').exists()).toBe(true);
    });

    it('should keep the hover-only dismiss button out of the tab order', async () => {
        const wrapper = await createWrapper({
            dismissable: true,
            onDismiss: () => {},
        });

        expect(wrapper.find('.sw-label__dismiss').attributes('tabindex')).toBe('-1');
    });

    it('should not be dismissable', async () => {
        const wrapper = await createWrapper({
            dismissable: false,
            onDismiss: () => {},
        });

        expect(wrapper.find('.sw-label__dismiss').exists()).toBe(false);
    });

    /**
     * Safari could not remove entries in dynamic product group conditions.
     * @regression
     * @see https://github.com/shopware/shopware/issues/15675
     */
    it('should prevent mousedown and emit dismiss only on click', async () => {
        const wrapper = await createWrapper({
            dismissable: true,
            onDismiss: () => {},
        });

        const dismissButton = wrapper.find('.sw-label__dismiss');
        const mousedownEvent = new MouseEvent('mousedown', {
            bubbles: true,
            cancelable: true,
        });

        dismissButton.element.dispatchEvent(mousedownEvent);

        await flushPromises();

        expect(mousedownEvent.defaultPrevented).toBe(true);
        expect(wrapper.emitted('dismiss')).toBeUndefined();

        await dismissButton.trigger('click');

        expect(wrapper.emitted('dismiss')).toHaveLength(1);
        expect(wrapper.emitted('selected')).toBeUndefined();
    });
});
