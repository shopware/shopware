/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import type {
    ContentSystemLayoutKeptDefault,
    ContentSystemLayoutOverviewItem,
} from 'src/core/service/api/content-system-layout-overview.api.service';

function item(overrides: Partial<ContentSystemLayoutOverviewItem> = {}): ContentSystemLayoutOverviewItem {
    return {
        id: 'product-detail-wide',
        name: 'Product Detail Wide',
        kind: 'product',
        status: 'published',
        lastEditedAt: '2026-12-01T10:00:00.000+00:00',
        createdAt: '2026-11-01T09:00:00.000+00:00',
        usage: 68,
        assignedCount: 68,
        keptLandingPageCount: 0,
        unused: false,
        default: false,
        defaultSalesChannels: [],
        workspaces: [],
        labelIds: [],
        ...overrides,
    };
}

function serverError(status: number, code: string) {
    return { response: { status, data: { errors: [{ code }] } } };
}

const b2bDefault: ContentSystemLayoutKeptDefault = {
    salesChannelId: 'b2b',
    salesChannelName: 'Madame Pinsel B2B',
    layoutId: 'product-detail-b2b',
    layoutName: 'Product Detail B2B',
};

const SNIPPETS = 'sw-experience-studio.overview.defaultModal';
const css = (element: string) => `.sw-experience-studio-overview-default-modal__${element}`;

async function createWrapper(
    props: { item?: ContentSystemLayoutOverviewItem } = {},
    keptDefaults: ContentSystemLayoutKeptDefault[] = [],
    loadError: unknown = null,
) {
    const overviewService = {
        getKeptDefaults: jest.fn(() => Promise.resolve(keptDefaults)),
        makeDefault: jest.fn(() => Promise.resolve()),
    };
    if (loadError !== null) {
        overviewService.getKeptDefaults.mockRejectedValue(loadError);
    }
    jest.spyOn(Shopware, 'Service').mockImplementation(((name: string) => {
        return { contentSystemLayoutOverviewService: overviewService }[name];
    }) as never);
    const notify = jest.spyOn(Shopware.Store.get('notification'), 'createNotification').mockReturnValue(null);

    const wrapper = mount(await wrapTestComponent('sw-experience-studio-overview-default-modal', { sync: true }), {
        props: { item: item(), ...props },
        global: {
            mocks: {
                // Shows the values of a snippet, so a test can read the names in it.
                $t: (key: string, values?: Record<string, unknown>) => (values ? `${key} ${JSON.stringify(values)}` : key),
            },
            stubs: {
                'mt-modal-root': {
                    props: { closable: { type: Boolean, default: true } },
                    emits: ['change'],
                    template:
                        '<div class="modal-root" :data-closable="String(closable)"><button class="modal-close" @click="$emit(\'change\', false)"></button><slot /></div>',
                },
                'mt-modal': {
                    props: ['title'],
                    template: '<div><h2 class="modal-title">{{ title }}</h2><slot /><slot name="footer" /></div>',
                },
                'mt-banner': { template: '<p><slot /></p>' },
                'mt-text': { props: ['as'], template: '<component :is="as ?? \'p\'"><slot /></component>' },
                'mt-button': {
                    props: [
                        'disabled',
                        'isLoading',
                    ],
                    template:
                        '<button type="button" :disabled="disabled || isLoading" :data-loading="isLoading"><slot /></button>',
                },
            },
        },
    });
    await flushPromises();

    return {
        wrapper,
        overviewService,
        notify,
        text: (element: string) => wrapper.find(css(element)),
        click: async (element: string): Promise<void> => {
            await wrapper.get(css(element)).trigger('click');
            await flushPromises();
        },
    };
}

/**
 * The merchant confirms a new default, see rule R5 of specs/content/experience-studio/layout-management.md.
 */
describe('src/module/sw-experience-studio/component/sw-experience-studio-overview-default-modal', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('@spec:ES-MANAGE-008 tells that each product without a template changes, without a number, and makes the template the default after the merchant confirms', async () => {
        const view = await createWrapper();

        expect(view.wrapper.get('.modal-title').text()).toBe(`${SNIPPETS}.title {"name":"Product Detail Wide"}`);
        expect(view.text('text').text()).toBe(`${SNIPPETS}.textProducts {"name":"Product Detail Wide"}`);
        expect(view.text('kept-defaults').exists()).toBe(false);
        expect(view.overviewService.getKeptDefaults).toHaveBeenCalledWith('product-detail-wide');

        await view.click('confirm');

        expect(view.overviewService.makeDefault).toHaveBeenCalledWith('product-detail-wide');
        expect(view.notify).toHaveBeenCalledWith(
            expect.objectContaining({
                variant: 'success',
                message: `${SNIPPETS}.changedProducts {"name":"Product Detail Wide"}`,
            }),
        );
        expect(view.wrapper.emitted('changed')).toHaveLength(1);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('@spec:ES-MANAGE-040 names each sales channel that keeps its own default', async () => {
        const view = await createWrapper({}, [b2bDefault]);

        expect(view.text('kept-defaults').text()).toContain(`${SNIPPETS}.keptDefaults`);
        expect(view.wrapper.findAll(css('kept-default')).map((keptDefault) => keptDefault.text())).toEqual([
            `${SNIPPETS}.keptDefault {"salesChannel":"Madame Pinsel B2B","layout":"Product Detail B2B"}`,
        ]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('tells of a sales channel that keeps its own default also when the user may not read its name', async () => {
        const view = await createWrapper({}, [{ ...b2bDefault, salesChannelName: null }]);

        expect(view.wrapper.findAll(css('kept-default')).map((keptDefault) => keptDefault.text())).toEqual([
            `${SNIPPETS}.keptDefaultHidden {"layout":"Product Detail B2B"}`,
        ]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('tells that each category without a template changes for a category template', async () => {
        const view = await createWrapper({ item: item({ id: 'sale-category', name: 'Sale category', kind: 'category' }) });

        expect(view.text('text').text()).toBe(`${SNIPPETS}.textCategories {"name":"Sale category"}`);

        await view.click('confirm');

        expect(view.notify).toHaveBeenCalledWith(
            expect.objectContaining({ message: `${SNIPPETS}.changedCategories {"name":"Sale category"}` }),
        );
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('changes nothing when the merchant cancels', async () => {
        const view = await createWrapper();

        await view.click('cancel');

        expect(view.wrapper.emitted('close')).toHaveLength(1);
        expect(view.overviewService.makeDefault).not.toHaveBeenCalled();
    });

    /**
     * Escape, the backdrop and the close button of Meteor would hide the modal while the change runs, and a failure
     * would then not be visible.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('cannot be closed while it changes the default', async () => {
        const view = await createWrapper();
        let finish: () => void = () => {};
        view.overviewService.makeDefault.mockReturnValueOnce(
            new Promise<void>((resolve) => {
                finish = resolve;
            }),
        );

        expect(view.wrapper.get('.modal-root').attributes('data-closable')).toBe('true');

        await view.click('confirm');

        expect(view.wrapper.get('.modal-root').attributes('data-closable')).toBe('false');

        finish();
        await flushPromises();

        expect(view.wrapper.get('.modal-root').attributes('data-closable')).toBe('true');
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('lets the merchant confirm only after it named the sales channels that keep their own default', async () => {
        const view = await createWrapper({}, [], serverError(500, 'FRAMEWORK__ERROR'));

        expect(view.text('error').text()).toBe(`${SNIPPETS}.loadFailed {"name":"Product Detail Wide"}`);
        expect(view.text('confirm').attributes('disabled')).toBeDefined();

        await view.click('confirm');

        expect(view.overviewService.makeDefault).not.toHaveBeenCalled();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('gives the reason when the merchant may not change the default, and keeps the modal open', async () => {
        const view = await createWrapper();
        view.overviewService.makeDefault.mockRejectedValueOnce(serverError(403, 'FRAMEWORK__MISSING_PRIVILEGE_ERROR'));

        await view.click('confirm');

        expect(view.text('error').text()).toBe(
            'sw-experience-studio.overview.default.locked {"name":"Product Detail Wide"}',
        );
        expect(view.wrapper.emitted('changed')).toBeUndefined();

        view.overviewService.makeDefault.mockRejectedValueOnce(serverError(500, 'FRAMEWORK__ERROR'));
        await view.click('confirm');

        expect(view.text('error').text()).toBe(`${SNIPPETS}.failed {"name":"Product Detail Wide"}`);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('says so and shows the current list when a different user deleted the template', async () => {
        const gone = serverError(404, 'CONTENT_SYSTEM__CONTENT_LAYOUT_NOT_FOUND');
        const view = await createWrapper({}, [], gone);

        expect(view.notify).toHaveBeenCalledWith(
            expect.objectContaining({
                variant: 'warning',
                message: 'sw-experience-studio.overview.itemMenu.notFound {"name":"Product Detail Wide"}',
            }),
        );
        expect(view.wrapper.emitted('items-changed')).toHaveLength(1);

        const saved = await createWrapper();
        saved.overviewService.makeDefault.mockRejectedValueOnce(gone);
        await saved.click('confirm');

        expect(saved.wrapper.emitted('items-changed')).toHaveLength(1);
    });
});
