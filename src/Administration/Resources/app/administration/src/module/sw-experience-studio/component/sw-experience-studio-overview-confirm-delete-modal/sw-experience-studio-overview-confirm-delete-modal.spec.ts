/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';

const css = (element: string) => `.sw-experience-studio-overview-confirm-delete-modal__${element}`;

async function createWrapper(remove: () => Promise<unknown>) {
    return mount(await wrapTestComponent('sw-experience-studio-overview-confirm-delete-modal', { sync: true }), {
        props: { title: 'Delete Hero ideas?', text: 'The items stay.', failedText: 'Hero ideas was not deleted.', remove },
        global: {
            stubs: {
                'mt-modal-root': {
                    props: ['closable'],
                    emits: ['change'],
                    template:
                        '<div class="modal-root-stub" :data-closable="closable"><button type="button" class="dismiss-stub" @click="$emit(\'change\', false)"></button><slot /></div>',
                },
                'mt-modal': {
                    props: ['title'],
                    template: '<div><h2 class="modal-title">{{ title }}</h2><slot /><slot name="footer" /></div>',
                },
                'mt-text': { template: '<p><slot /></p>' },
                'mt-banner': { template: '<p><slot /></p>' },
                'mt-button': { template: '<button type="button"><slot /></button>' },
            },
        },
    });
}

describe('module/sw-experience-studio/component/sw-experience-studio-overview-confirm-delete-modal', () => {
    /** @characterization */
    it('deletes only after the merchant confirms, and then tells so', async () => {
        const remove = jest.fn(() => Promise.resolve());
        const wrapper = await createWrapper(remove);

        expect(wrapper.get('.modal-title').text()).toBe('Delete Hero ideas?');
        expect(wrapper.text()).toContain('The items stay.');
        expect(remove).not.toHaveBeenCalled();

        await wrapper.get(css('confirm')).trigger('click');
        await flushPromises();

        expect(remove).toHaveBeenCalledTimes(1);
        expect(wrapper.emitted('deleted')).toHaveLength(1);
        expect(wrapper.find(css('error')).exists()).toBe(false);
    });

    /** @characterization */
    it('closes without a delete when the merchant cancels or dismisses it', async () => {
        const remove = jest.fn(() => Promise.resolve());
        const wrapper = await createWrapper(remove);

        await wrapper.get(css('cancel')).trigger('click');
        await wrapper.get('.dismiss-stub').trigger('click');

        expect(wrapper.emitted('close')).toHaveLength(2);
        expect(remove).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('stays open and tells the merchant when the delete failed', async () => {
        const wrapper = await createWrapper(() => Promise.reject(new Error('failed')));

        await wrapper.get(css('confirm')).trigger('click');
        await flushPromises();

        expect(wrapper.get(css('error')).text()).toBe('Hero ideas was not deleted.');
        expect(wrapper.emitted('deleted')).toBeUndefined();
        expect(wrapper.get('.modal-root-stub').attributes('data-closable')).toBe('true');
    });

    /**
     * A delete that runs cannot be cancelled, so the modal cannot be closed and a second click deletes nothing more.
     * @characterization
     */
    it('cannot be closed while it deletes', async () => {
        let finish: () => void = () => {};
        const remove = jest.fn(
            () =>
                new Promise<void>((resolve) => {
                    finish = resolve;
                }),
        );
        const wrapper = await createWrapper(remove);

        await wrapper.get(css('confirm')).trigger('click');
        await wrapper.get(css('confirm')).trigger('click');
        await wrapper.get('.dismiss-stub').trigger('click');

        expect(remove).toHaveBeenCalledTimes(1);
        expect(wrapper.get('.modal-root-stub').attributes('data-closable')).toBe('false');
        expect(wrapper.emitted('close')).toBeUndefined();

        finish();
        await flushPromises();

        expect(wrapper.emitted('deleted')).toHaveLength(1);
    });
});
