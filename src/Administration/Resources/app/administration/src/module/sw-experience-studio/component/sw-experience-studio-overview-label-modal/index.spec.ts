import { mount } from '@vue/test-utils';
import type { ContentSystemLayoutLabel } from 'src/core/service/api/content-system-layout-label.api.service';

const COMPONENTS = {
    'sw-experience-studio-overview-label-modal': () =>
        import('src/module/sw-experience-studio/component/sw-experience-studio-overview-label-modal'),
    'sw-experience-studio-overview-label-chip': () =>
        import('src/module/sw-experience-studio/component/sw-experience-studio-overview-label-chip'),
};

/**
 * The module registers the components with the next change to its index file. Until then they have no entry in the
 * import map of `wrapTestComponent`, so the test registers them. It does so through `componentFactory`, because the
 * generator of that map reads each direct call of the register method in `src/`, also in a spec file.
 */
async function buildComponent(name: keyof typeof COMPONENTS) {
    const componentFactory = Shopware.Component;

    if (!componentFactory.getComponentRegistry().has(name)) {
        componentFactory.register(name, COMPONENTS[name]);
    }

    return componentFactory.build(name);
}

const legal: ContentSystemLayoutLabel = { id: 'label-legal', name: 'Legal', color: 'grey', itemCount: 1 };
const autumn: ContentSystemLayoutLabel = { id: 'label-autumn', name: 'Autumn 2026', color: 'orange', itemCount: 4 };
const labels = [
    autumn,
    legal,
];

function serverError(status: number, code: string) {
    return { response: { status, data: { errors: [{ code }] } } };
}

async function createWrapper(props: Record<string, unknown> = {}) {
    const labelService = {
        createLabel: jest.fn((data: { name: string; color: string }) => Promise.resolve({ id: 'label-new', ...data })),
        updateLabel: jest.fn((id: string, data: { name: string; color: string }) => Promise.resolve({ id, ...data })),
        deleteLabel: jest.fn(() => Promise.resolve()),
    };

    jest.spyOn(Shopware, 'Service').mockImplementation(((name: string) => {
        return { contentSystemLayoutLabelService: labelService }[name];
    }) as never);

    const wrapper = mount(await buildComponent('sw-experience-studio-overview-label-modal'), {
        props: { labels, ...props },
        global: {
            mocks: {
                // Shows the values of a snippet, so a test can read the number of items.
                $t: (key: string, values?: Record<string, unknown>) => (values ? `${key} ${JSON.stringify(values)}` : key),
            },
            stubs: {
                'sw-experience-studio-overview-label-chip': await buildComponent('sw-experience-studio-overview-label-chip'),
                'mt-modal-root': {
                    emits: ['change'],
                    template: '<div><button class="modal-close" @click="$emit(\'change\', false)"></button><slot /></div>',
                },
                'mt-modal': {
                    props: ['title'],
                    template: '<div><h2 class="modal-title">{{ title }}</h2><slot /><slot name="footer" /></div>',
                },
                'mt-banner': { template: '<p><slot /></p>' },
                'mt-text': { template: '<p><slot /></p>' },
                'mt-button': {
                    props: ['disabled'],
                    template: '<button type="button" :disabled="disabled"><slot /></button>',
                },
                'mt-text-field': {
                    inheritAttrs: false,
                    props: [
                        'modelValue',
                        'error',
                    ],
                    emits: ['update:modelValue'],
                    template: `<label v-bind="$attrs"><input :value="modelValue" @input="$emit('update:modelValue', $event.target.value)"><span v-if="error" class="field-error">{{ error.detail }}</span></label>`,
                },
            },
        },
    });

    const css = (element: string) => `.sw-experience-studio-overview-label-modal__${element}`;
    const nameInput = () => wrapper.get<HTMLInputElement>(`${css('name')} input`);
    const selectedColor = () => wrapper.get<HTMLInputElement>(`${css('radio')}:checked`).element.value;
    const selectColor = async (color: string): Promise<void> => {
        await wrapper.get(`${css('radio')}[value="${color}"]`).setValue(true);
    };
    const click = async (element: string): Promise<void> => {
        await wrapper.get(css(element)).trigger('click');
        await flushPromises();
    };
    const canSave = () => wrapper.get(css('save')).attributes('disabled') === undefined;
    const title = () => wrapper.get('.modal-title').text();

    return { wrapper, labelService, css, nameInput, selectedColor, selectColor, click, canSave, title };
}

/**
 * The merchant creates, changes and deletes labels in the Overview, see rules R13 and R14 of
 * specs/content/experience-studio/layout-management.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-overview-label-modal', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    /** @behavior */
    it('creates a label with a name and a colour', async () => {
        const view = await createWrapper();

        expect(view.title()).toBe('sw-experience-studio.overview.label.modal.titleCreate');
        expect(view.canSave()).toBe(false);
        expect(view.wrapper.find(view.css('delete')).exists()).toBe(false);

        await view.nameInput().setValue('  Summer ');
        await view.selectColor('pink');

        expect(view.wrapper.get(`${view.css('preview')} .sw-experience-studio-overview-label-chip`).text()).toBe('Summer');
        expect(view.wrapper.get(`${view.css('preview')} .sw-experience-studio-overview-label-chip`).classes()).toContain(
            'is--pink',
        );

        await view.click('save');

        expect(view.labelService.createLabel).toHaveBeenCalledWith({ name: 'Summer', color: 'pink' });
        expect(view.wrapper.emitted('saved')).toEqual([[{ id: 'label-new', name: 'Summer', color: 'pink' }]]);
    });

    /** @characterization */
    it('offers each colour of the palette and suggests the first colour that no label has', async () => {
        const view = await createWrapper();

        expect(view.wrapper.findAll<HTMLInputElement>(view.css('radio')).map((radio) => radio.element.value)).toEqual([
            'grey',
            'orange',
            'amber',
            'yellow',
            'green',
            'teal',
            'purple',
            'pink',
            'red',
        ]);
        expect(view.selectedColor()).toBe('amber');
    });

    /** @behavior */
    it('changes the name and the colour of a label', async () => {
        const view = await createWrapper({ label: legal });

        expect(view.title()).toBe('sw-experience-studio.overview.label.modal.titleEdit');
        expect(view.nameInput().element.value).toBe('Legal');
        expect(view.selectedColor()).toBe('grey');

        await view.nameInput().setValue('Law');
        await view.selectColor('purple');
        await view.click('save');

        expect(view.labelService.updateLabel).toHaveBeenCalledWith('label-legal', { name: 'Law', color: 'purple' });
        expect(view.labelService.createLabel).not.toHaveBeenCalled();
        expect(view.wrapper.emitted('saved')).toEqual([[{ id: 'label-legal', name: 'Law', color: 'purple' }]]);
    });

    /** @characterization */
    it('does not save a name that a different label has, but keeps the name of the label itself', async () => {
        const view = await createWrapper({ label: legal });

        expect(view.canSave()).toBe(true);
        expect(view.wrapper.find('.field-error').exists()).toBe(false);

        await view.nameInput().setValue(' autumn 2026');

        expect(view.canSave()).toBe(true);

        await view.nameInput().setValue(' Autumn 2026');

        expect(view.canSave()).toBe(false);
        expect(view.wrapper.get('.field-error').text()).toBe(
            'sw-experience-studio.overview.label.modal.error.nameNotUnique',
        );

        await view.click('save');

        expect(view.labelService.updateLabel).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('does not save a name of more than 255 characters', async () => {
        const view = await createWrapper();

        await view.nameInput().setValue('a'.repeat(256));
        expect(view.canSave()).toBe(false);
        expect(view.wrapper.get('.field-error').text()).toBe('sw-experience-studio.overview.label.modal.nameTooLong');

        await view.nameInput().setValue('a'.repeat(255));
        expect(view.canSave()).toBe(true);
        expect(view.wrapper.find('.field-error').exists()).toBe(false);
    });

    /** @behavior */
    it.each([
        [
            'a different user created a label with this name',
            serverError(409, 'CONTENT_SYSTEM__LAYOUT_LABEL_NAME_NOT_UNIQUE'),
            'error.nameNotUnique',
        ],
        [
            'a different user deleted the label',
            serverError(404, 'CONTENT_SYSTEM__LAYOUT_LABEL_NOT_FOUND'),
            'error.notFound',
        ],
        [
            'the server fails',
            new Error('Network Error'),
            'error.saveFailed',
        ],
    ])('tells that the change failed when %s', async (_reason, error, snippet) => {
        const view = await createWrapper({ label: legal });

        view.labelService.updateLabel.mockRejectedValueOnce(error);
        await view.nameInput().setValue('Law');
        await view.click('save');

        expect(view.wrapper.get(view.css('error')).text()).toContain(`sw-experience-studio.overview.label.modal.${snippet}`);
        expect(view.wrapper.emitted('saved')).toBeUndefined();
        expect(view.canSave()).toBe(true);
    });

    /** @behavior */
    it('deletes a label after it told that the delete removes the label from all items', async () => {
        const view = await createWrapper({ label: autumn });

        await view.click('delete');

        expect(view.title()).toBe('sw-experience-studio.overview.label.modal.titleDelete');
        expect(view.wrapper.get(view.css('delete-text')).text()).toBe(
            'sw-experience-studio.overview.label.modal.deleteText {"name":"Autumn 2026","count":4}',
        );
        expect(view.wrapper.find(view.css('form')).exists()).toBe(false);
        expect(view.labelService.deleteLabel).not.toHaveBeenCalled();

        await view.click('confirm-delete');

        expect(view.labelService.deleteLabel).toHaveBeenCalledWith('label-autumn');
        expect(view.wrapper.emitted('deleted')).toEqual([['label-autumn']]);
    });

    /** @behavior */
    it('keeps the label when the merchant cancels the delete', async () => {
        const view = await createWrapper({ label: autumn });

        await view.click('delete');
        await view.click('cancel-delete');

        expect(view.wrapper.find(view.css('form')).exists()).toBe(true);
        expect(view.labelService.deleteLabel).not.toHaveBeenCalled();
        expect(view.wrapper.emitted('deleted')).toBeUndefined();
        expect(view.wrapper.emitted('close')).toBeUndefined();
    });

    /** @characterization */
    it('shows only the confirmation in the mode delete and closes when the merchant cancels', async () => {
        const view = await createWrapper({ label: autumn, mode: 'delete' });

        expect(view.wrapper.find(view.css('form')).exists()).toBe(false);
        expect(view.wrapper.get(view.css('delete-text')).text()).toContain('"count":4');

        await view.click('cancel-delete');

        expect(view.labelService.deleteLabel).not.toHaveBeenCalled();
        expect(view.wrapper.emitted('close')).toHaveLength(1);
    });

    /** @characterization */
    it('counts a label that a different user deleted already as deleted', async () => {
        const view = await createWrapper({ label: autumn, mode: 'delete' });

        view.labelService.deleteLabel.mockRejectedValueOnce(serverError(404, 'CONTENT_SYSTEM__LAYOUT_LABEL_NOT_FOUND'));
        await view.click('confirm-delete');

        expect(view.wrapper.emitted('deleted')).toEqual([['label-autumn']]);
    });

    /** @behavior */
    it('tells that the delete failed and keeps the label', async () => {
        const view = await createWrapper({ label: autumn, mode: 'delete' });

        view.labelService.deleteLabel.mockRejectedValueOnce(new Error('Network Error'));
        await view.click('confirm-delete');

        expect(view.wrapper.get(view.css('error')).text()).toContain(
            'sw-experience-studio.overview.label.modal.error.deleteFailed',
        );
        expect(view.wrapper.emitted('deleted')).toBeUndefined();
    });

    /** @characterization */
    it('closes with the cancel button and with the close of the modal', async () => {
        const view = await createWrapper({ label: legal });

        await view.click('cancel');
        await view.wrapper.get('.modal-close').trigger('click');

        expect(view.wrapper.emitted('close')).toHaveLength(2);
        expect(view.labelService.updateLabel).not.toHaveBeenCalled();
    });
});
