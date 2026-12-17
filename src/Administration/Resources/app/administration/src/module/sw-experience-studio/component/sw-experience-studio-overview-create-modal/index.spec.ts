import { mount } from '@vue/test-utils';
import type { ContentSystemLayoutOverviewKind } from 'src/core/service/api/content-system-layout-overview.api.service';

const textFieldStub = {
    inheritAttrs: false,
    props: [
        'modelValue',
        'error',
    ],
    emits: ['update:modelValue'],
    template: `<label v-bind="$attrs"><input :value="modelValue" @input="$emit('update:modelValue', $event.target.value)"><span v-if="error" class="field-error">{{ error.detail }}</span></label>`,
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

async function createWrapper(kind: ContentSystemLayoutOverviewKind | null, searchSalesChannels?: jest.Mock) {
    const overviewService = { create: jest.fn(() => Promise.resolve({ id: 'new-layout', landingPageId: null })) };
    const salesChannels = [
        { id: 'de', translated: { name: 'Madame Pinsel DE' } },
        { id: 'at', translated: { name: 'Madame Pinsel AT' } },
    ];
    const search = searchSalesChannels ?? jest.fn(() => Promise.resolve(salesChannels));
    const repositoryFactory = { create: () => ({ search }) };

    jest.spyOn(Shopware, 'Service').mockImplementation(((name: string) => {
        return { contentSystemLayoutOverviewService: overviewService, repositoryFactory }[name];
    }) as never);

    const notify = jest.spyOn(Shopware.Store.get('notification'), 'createNotification').mockReturnValue(null);

    const wrapper = mount(await wrapTestComponent('sw-experience-studio-overview-create-modal', { sync: true }), {
        props: { kind },
        global: {
            mocks: {
                $t: (key: string, values?: Record<string, unknown>) => (values ? `${key} ${JSON.stringify(values)}` : key),
            },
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

    return { wrapper, overviewService, notify, search, css, enterName, selectKind, selectedKind, create, canCreate };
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
    it('asks for the URL and the sales channels of a page, and tells that it created the page @spec:ES-MANAGE-032', async () => {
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
        expect(view.notify).toHaveBeenCalledWith(
            expect.objectContaining({
                variant: 'success',
                message: 'sw-experience-studio.overview.create.created {"name":"Winter sale"}',
            }),
        );
        expect(view.wrapper.emitted('created')).toEqual([['new-layout']]);
    });

    /**
     * @characterization
     * A headless sales channel delivers a landing page through the Store API, so the field does not filter by type, as
     * in the landing page detail.
     */
    it('offers every sales channel for a page, of every type', async () => {
        const search = jest.fn(() =>
            Promise.resolve([
                { id: 'de', translated: { name: 'Madame Pinsel DE' } },
                { id: 'app', translated: { name: 'Madame Pinsel App' } },
            ]),
        );
        const view = await createWrapper('landing_page', search);

        expect(search).toHaveBeenCalledWith(expect.objectContaining({ filters: [] }));
        expect(view.wrapper.get(view.css('sales-channels')).text()).toContain('Madame Pinsel App');
    });

    /**
     * A template needs no sales channel, and the field needs no total.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('loads the sales channels only once the kind is a page, once and without a total', async () => {
        const view = await createWrapper(null);

        await view.selectKind('product');

        expect(view.search).not.toHaveBeenCalled();

        await view.selectKind('landing_page');
        await flushPromises();
        await view.selectKind('category');
        await view.selectKind('landing_page');
        await flushPromises();

        expect(view.search).toHaveBeenCalledTimes(1);
        expect(view.search).toHaveBeenCalledWith(expect.objectContaining({ totalCountMode: 0 }));
        expect(view.wrapper.find(`${view.css('sales-channels')} [data-value="de"]`).exists()).toBe(true);
    });

    /**
     * A page is the layout, and its landing page shows it, so the dialog names the kinds as the Overview does.
     * @characterization
     */
    it('names the kinds as the Overview does', async () => {
        const view = await createWrapper(null);

        expect(
            view.wrapper.findAll('.sw-experience-studio-create-wizard__type-option').map((option) => option.text()),
        ).toEqual([
            'sw-experience-studio.overview.kind.category',
            'sw-experience-studio.overview.kind.product',
            'sw-experience-studio.overview.kind.landingPage',
        ]);
    });

    /** @behavior */
    it('asks for the kind when the view has more than one kind @spec:ES-MANAGE-004', async () => {
        const view = await createWrapper(null);

        expect(
            view.wrapper
                .findAll('.sw-experience-studio-create-wizard__type-option')
                .map((option) => option.attributes('id')),
        ).toEqual([
            'sw-experience-studio-create-wizard-type-category',
            'sw-experience-studio-create-wizard-type-product',
            'sw-experience-studio-create-wizard-type-landing_page',
        ]);
        expect(view.selectedKind().exists()).toBe(false);

        await view.enterName('Sale category');

        expect(view.canCreate()).toBe(false);

        await view.selectKind('category');
        await view.create();

        expect(view.overviewService.create).toHaveBeenCalledWith({ name: 'Sale category', kind: 'category' });
        expect(view.wrapper.emitted('created')).toEqual([['new-layout']]);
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

        expect(view.wrapper.get(view.css('create-error')).text()).toBe(
            'sw-experience-studio.overview.create.error.failed {"name":"Sale category"}',
        );
        expect(view.notify).not.toHaveBeenCalled();
        expect(view.wrapper.emitted('created')).toBeUndefined();
        expect(view.wrapper.emitted('close')).toBeUndefined();
    });

    /**
     * Example ES-MANAGE-033 of the spec: the Overview creates nothing and tells that an item has the name.
     * @behavior
     */
    it('tells at the name that an item has it already, until the merchant changes the name', async () => {
        const view = await createWrapper('category');
        view.overviewService.create.mockRejectedValueOnce({
            response: { status: 409, data: { errors: [{ code: 'CONTENT_SYSTEM__LAYOUT_NAME_NOT_UNIQUE' }] } },
        });

        await view.enterName('Sale category');
        await view.create();

        expect(view.wrapper.get('.field-error').text()).toBe('sw-experience-studio.overview.create.error.nameNotUnique');
        expect(view.wrapper.find(view.css('create-error')).exists()).toBe(false);
        expect(view.canCreate()).toBe(false);
        expect(view.wrapper.emitted('created')).toBeUndefined();

        await view.enterName('Sale category 2026');

        expect(view.wrapper.find('.field-error').exists()).toBe(false);
        expect(view.canCreate()).toBe(true);
    });

    /** @characterization */
    it('tells that a name of more than 255 characters is too long', async () => {
        const view = await createWrapper('category');

        await view.enterName('a'.repeat(256));

        expect(view.wrapper.get('.field-error').text()).toBe('sw-experience-studio.overview.create.nameTooLong');
        expect(view.canCreate()).toBe(false);
    });

    /**
     * The server takes a URL with up to 255 characters, and a longer one failed without naming the field.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('tells at the URL that a URL of more than 255 characters is too long, and creates no page with it', async () => {
        const view = await createWrapper('landing_page');

        await view.enterName('Winter sale');
        await view.wrapper.get(`${view.css('sales-channels')} [data-value="de"]`).trigger('click');
        await view.wrapper.get(`${view.css('url')} input`).setValue('a'.repeat(255));

        expect(view.wrapper.find(`${view.css('url')} .field-error`).exists()).toBe(false);
        expect(view.canCreate()).toBe(true);

        await view.wrapper.get(`${view.css('url')} input`).setValue('a'.repeat(256));

        expect(view.wrapper.get(`${view.css('url')} .field-error`).text()).toBe(
            'sw-experience-studio.overview.create.urlTooLong',
        );
        expect(view.canCreate()).toBe(false);

        await view.create();

        expect(view.overviewService.create).not.toHaveBeenCalled();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('tells when the role of the merchant may not create the item, and stays open', async () => {
        const view = await createWrapper('landing_page');
        view.overviewService.create.mockRejectedValueOnce({
            response: { status: 403, data: { errors: [{ code: 'FRAMEWORK__MISSING_PRIVILEGE_ERROR' }] } },
        });

        await view.enterName('Winter sale');
        await view.wrapper.get(`${view.css('url')} input`).setValue('winter-sale');
        await view.wrapper.get(`${view.css('sales-channels')} [data-value="de"]`).trigger('click');
        await view.create();

        expect(view.wrapper.get(view.css('create-error')).text()).toBe(
            'sw-experience-studio.overview.create.error.notAllowed {"name":"Winter sale"}',
        );
        expect(view.wrapper.emitted('created')).toBeUndefined();
        expect(view.wrapper.emitted('close')).toBeUndefined();
    });

    /** @characterization */
    it('tells when it cannot load the sales channels of a page, and loads them again on request', async () => {
        const search = jest
            .fn()
            .mockRejectedValueOnce(new Error('failed'))
            .mockResolvedValue([{ id: 'de', translated: { name: 'Madame Pinsel DE' } }]);
        const view = await createWrapper('landing_page', search);

        expect(view.wrapper.get(view.css('sales-channel-error')).text()).toContain(
            'sw-experience-studio.overview.create.error.salesChannelsFailed',
        );

        await view.wrapper.get(view.css('sales-channel-retry')).trigger('click');
        await flushPromises();

        expect(view.wrapper.find(view.css('sales-channel-error')).exists()).toBe(false);
        expect(view.wrapper.find(`${view.css('sales-channels')} [data-value="de"]`).exists()).toBe(true);
    });

    /** @behavior */
    it('closes without creating when the merchant cancels', async () => {
        const view = await createWrapper('category');

        await view.wrapper.get('.modal-close').trigger('click');

        expect(view.overviewService.create).not.toHaveBeenCalled();
        expect(view.wrapper.emitted('close')).toHaveLength(1);
    });
});
