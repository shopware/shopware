import { mount } from '@vue/test-utils';
import type { ContentSystemLayoutOverviewKind } from 'src/core/service/api/content-system-layout-overview.api.service';

const textFieldStub = {
    inheritAttrs: false,
    props: ['modelValue'],
    emits: ['update:modelValue'],
    template: `<label v-bind="$attrs"><input :value="modelValue" @input="$emit('update:modelValue', $event.target.value)"></label>`,
};

const selectStub = {
    inheritAttrs: false,
    props: { modelValue: null, options: Array, enableMultiSelection: Boolean },
    emits: ['update:modelValue'],
    template: `<div v-bind="$attrs">
        <button v-for="option in options" :key="option.value" type="button" :data-value="option.value"
            @click="$emit('update:modelValue', enableMultiSelection ? [...(modelValue ?? []), option.value] : option.value)">{{ option.label }}</button>
    </div>`,
};

async function createWrapper(kind: ContentSystemLayoutOverviewKind | null) {
    const overviewService = { create: jest.fn(() => Promise.resolve({ id: 'new-layout', landingPageId: null })) };
    const salesChannels = [
        { id: 'de', translated: { name: 'Madame Pinsel DE' } },
        { id: 'at', translated: { name: 'Madame Pinsel AT' } },
    ];
    const repositoryFactory = { create: () => ({ search: () => Promise.resolve(salesChannels) }) };

    jest.spyOn(Shopware, 'Service').mockImplementation(((name: string) => {
        return { contentSystemLayoutOverviewService: overviewService, repositoryFactory }[name];
    }) as never);

    const wrapper = mount(await wrapTestComponent('sw-experience-studio-overview-create-modal', { sync: true }), {
        props: { kind },
        global: {
            stubs: {
                'sw-experience-studio-create-wizard': await wrapTestComponent('sw-experience-studio-create-wizard', {
                    sync: true,
                }),
                'sw-modal': {
                    emits: ['modal-close'],
                    template:
                        '<div><button class="modal-close" @click="$emit(\'modal-close\')"></button><slot /><slot name="modal-footer" /></div>',
                },
                'mt-banner': { template: '<p><slot /></p>' },
                'mt-text': { template: '<p><slot /></p>' },
                'mt-icon': true,
                'mt-empty-state': true,
                'mt-button': {
                    props: ['disabled'],
                    template: '<button type="button" :disabled="disabled"><slot /></button>',
                },
                'mt-text-field': textFieldStub,
                'mt-select': selectStub,
            },
        },
    });

    await flushPromises();

    const css = (element: string) => `.sw-experience-studio-overview-create-modal__${element}`;
    const enterName = async (value: string): Promise<void> => {
        await wrapper.get('.sw-experience-studio-create-wizard__name input').setValue(value);
    };
    const selectKind = async (value: ContentSystemLayoutOverviewKind): Promise<void> => {
        await wrapper.get(`#sw-experience-studio-create-wizard-type-${value}`).trigger('click');
    };
    const selectedKind = () => wrapper.find('.sw-experience-studio-create-wizard__type-option.is--selected');
    const create = async (): Promise<void> => {
        await wrapper.findAll('button').at(-1)!.trigger('click');
        await flushPromises();
    };
    const canCreate = () => wrapper.findAll('button').at(-1)!.attributes('disabled') === undefined;

    return { wrapper, overviewService, css, enterName, selectKind, selectedKind, create, canCreate };
}

/**
 * The create action of the Overview, see rule R2 of specs/content/experience-studio/layout-management.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-overview-create-modal', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    /** @behavior */
    it('creates a template of the kind of the view with only a name', async () => {
        const view = await createWrapper('product');

        expect(view.selectedKind().attributes('id')).toBe('sw-experience-studio-create-wizard-type-product');
        expect(view.wrapper.find(view.css('page')).exists()).toBe(false);

        await view.enterName('  Product Detail Wide ');
        await view.create();

        expect(view.overviewService.create).toHaveBeenCalledWith({ name: 'Product Detail Wide', kind: 'product' });
        expect(view.wrapper.emitted('created')).toEqual([['new-layout']]);
    });

    /** @behavior */
    it('asks for the URL and the storefronts of a page', async () => {
        const view = await createWrapper('landing_page');

        await view.enterName('Winter sale');

        expect(view.canCreate()).toBe(false);

        await view.wrapper.get(`${view.css('url')} input`).setValue('winter-sale');
        await view.wrapper.get(`${view.css('sales-channels')} [data-value="de"]`).trigger('click');

        expect(view.canCreate()).toBe(true);

        await view.create();

        expect(view.overviewService.create).toHaveBeenCalledWith({
            name: 'Winter sale',
            kind: 'landing_page',
            url: 'winter-sale',
            salesChannelIds: ['de'],
        });
    });

    /** @behavior */
    it('asks for the kind when the view has more than one kind', async () => {
        const view = await createWrapper(null);

        expect(view.selectedKind().exists()).toBe(false);

        await view.enterName('Sale category');

        expect(view.canCreate()).toBe(false);

        await view.selectKind('category');
        await view.create();

        expect(view.overviewService.create).toHaveBeenCalledWith({ name: 'Sale category', kind: 'category' });
    });

    /** @behavior */
    it.each([
        ['no name', ''],
        ['only spaces', '   '],
        ['more than 255 characters', 'a'.repeat(256)],
    ])('does not create an item with %s', async (_case, name) => {
        const view = await createWrapper('category');

        await view.enterName(name);

        expect(view.canCreate()).toBe(false);

        await view.create();

        expect(view.overviewService.create).not.toHaveBeenCalled();
        expect(view.wrapper.emitted('created')).toBeUndefined();
    });

    /** @behavior */
    it('tells which item it could not create and stays open', async () => {
        const view = await createWrapper('category');
        view.overviewService.create.mockRejectedValueOnce(new Error('failed'));

        await view.enterName('Sale category');
        await view.create();

        expect(view.wrapper.get(view.css('create-error')).text()).toBe('sw-experience-studio.overview.create.error.failed');
        expect(view.wrapper.emitted('created')).toBeUndefined();
        expect(view.wrapper.emitted('close')).toBeUndefined();
    });

    /** @behavior */
    it('closes without creating when the merchant cancels', async () => {
        const view = await createWrapper('category');

        await view.wrapper.get('.modal-close').trigger('click');

        expect(view.overviewService.create).not.toHaveBeenCalled();
        expect(view.wrapper.emitted('close')).toHaveLength(1);
    });
});
