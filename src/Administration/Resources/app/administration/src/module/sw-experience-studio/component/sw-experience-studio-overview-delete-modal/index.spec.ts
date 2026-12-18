/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';

function item(overrides: Partial<ContentSystemLayoutOverviewItem>): ContentSystemLayoutOverviewItem {
    return {
        id: 'layout-1',
        name: 'Black Week',
        kind: 'landing_page',
        status: 'published',
        lastEditedAt: '2026-12-01T10:00:00.000+00:00',
        createdAt: '2026-11-01T09:00:00.000+00:00',
        usage: null,
        assignedCount: 0,
        keptLandingPageCount: 0,
        unused: true,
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

const SNIPPETS = 'sw-experience-studio.overview.deleteModal';
const css = (element: string) => `.sw-experience-studio-overview-delete-modal__${element}`;

async function createWrapper(props: { item: ContentSystemLayoutOverviewItem; defaultExists?: boolean }) {
    const overviewService = { delete: jest.fn(() => Promise.resolve()) };
    jest.spyOn(Shopware, 'Service').mockImplementation(((name: string) => {
        return { contentSystemLayoutOverviewService: overviewService }[name];
    }) as never);
    const notify = jest.spyOn(Shopware.Store.get('notification'), 'createNotification').mockReturnValue(null);

    const wrapper = mount(await wrapTestComponent('sw-experience-studio-overview-delete-modal', { sync: true }), {
        props: { defaultExists: true, ...props },
        global: {
            mocks: {
                // Shows the values of a snippet, so a test can read the names and numbers in it.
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
                'mt-text': { template: '<p><slot /></p>' },
                'mt-button': {
                    props: ['disabled'],
                    template: '<button type="button" :disabled="disabled"><slot /></button>',
                },
            },
        },
    });

    return {
        wrapper,
        overviewService,
        notify,
        text: (element: string) => wrapper.find(css(element)),
        click: async (element: string): Promise<void> => {
            await wrapper.get(css(element)).trigger('click');
            await flushPromises();
        },
        buttons: () => wrapper.findAll('button:not(.modal-close)').map((button) => button.text()),
    };
}

/**
 * The merchant confirms the delete of an item, see rules R7, R8 and R11 of
 * specs/content/experience-studio/layout-management.md and rule R8 of
 * specs/content/experience-studio/layout-workspaces.md.
 */
describe('src/module/sw-experience-studio/component/sw-experience-studio-overview-delete-modal', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('tells that the delete removes an unused page from all sales channels, and nothing else @spec:ES-WORKSPACES-009', async () => {
        const view = await createWrapper({ item: item({}) });

        expect(view.wrapper.get('.modal-title').text()).toBe(`${SNIPPETS}.title {"name":"Black Week"}`);
        expect(view.text('text').text()).toBe(`${SNIPPETS}.text {"name":"Black Week"}`);
        expect(view.text('unpublished-changes').exists()).toBe(false);
        expect(view.text('workspaces').exists()).toBe(false);
        expect(view.text('assignments').exists()).toBe(false);
        expect(view.text('landing-pages').exists()).toBe(false);
        expect(view.text('kept-landing-pages').exists()).toBe(false);
        expect(view.buttons()).toEqual([
            'global.default.cancel',
            'global.default.delete',
        ]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('tells that the delete also removes the unpublished changes and names the workspaces of the item @spec:ES-WORKSPACES-009', async () => {
        const view = await createWrapper({
            item: item({
                name: 'Inspiration',
                status: 'unpublished_changes',
                workspaces: [
                    { id: 'spring', name: 'Spring collection 2027', change: 'changed' },
                    { id: 'hero', name: 'Hero ideas', change: 'unchanged' },
                ],
            }),
        });

        expect(view.text('unpublished-changes').text()).toBe(`${SNIPPETS}.unpublishedChanges {"name":"Inspiration"}`);
        expect(view.text('workspaces').text()).toBe(
            `${SNIPPETS}.workspaces {"name":"Inspiration","workspaces":"Spring collection 2027, Hero ideas"}`,
        );
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it.each([
        ['product', true, 'useDefaultProducts'],
        ['product', false, 'noDefaultProducts'],
        ['category', true, 'useDefaultCategories'],
        ['category', false, 'noDefaultCategories'],
    ] as const)(
        'tells how many entities are assigned to a %s template, with a default: %s',
        async (kind, defaultExists, snippet) => {
            const view = await createWrapper({
                item: item({ name: 'Product Detail Wide', kind, assignedCount: 68 }),
                defaultExists,
            });

            expect(view.text('assignments').text()).toBe(`${SNIPPETS}.${snippet} {"name":"Product Detail Wide","count":68}`);
            expect(view.text('landing-pages').exists()).toBe(false);
        },
    );

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('offers to delete a page only together with its landing pages, or to cancel @spec:ES-MANAGE-027', async () => {
        const view = await createWrapper({ item: item({ name: 'Summer sale', assignedCount: 2, unused: false }) });

        expect(view.text('landing-pages').text()).toBe(`${SNIPPETS}.landingPages {"name":"Summer sale","count":2}`);
        expect(view.text('assignments').exists()).toBe(false);
        expect(view.buttons()).toEqual([
            'global.default.cancel',
            `${SNIPPETS}.confirmWithLandingPages {"count":2}`,
        ]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('tells how many landing pages the delete deletes, and how many stay and show a different page @spec:ES-MANAGE-048', async () => {
        const view = await createWrapper({
            item: item({ name: 'Austria special', assignedCount: 1, keptLandingPageCount: 1, unused: false }),
        });

        expect(view.text('landing-pages').text()).toBe(`${SNIPPETS}.landingPages {"name":"Austria special","count":1}`);
        expect(view.text('kept-landing-pages').text()).toBe(
            `${SNIPPETS}.keptLandingPages {"name":"Austria special","count":1}`,
        );
        expect(view.buttons()).toEqual([
            'global.default.cancel',
            `${SNIPPETS}.confirmWithLandingPages {"count":1}`,
        ]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('offers to delete only a page whose landing page stays and shows a different page @spec:ES-MANAGE-053', async () => {
        const view = await createWrapper({
            item: item({ name: 'Summer DE', assignedCount: 0, keptLandingPageCount: 1, unused: false }),
        });

        expect(view.text('landing-pages').exists()).toBe(false);
        expect(view.text('kept-landing-pages').text()).toBe(`${SNIPPETS}.keptLandingPages {"name":"Summer DE","count":1}`);
        expect(view.buttons()).toEqual([
            'global.default.cancel',
            'global.default.delete',
        ]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('offers to delete only the page when each of its landing pages stays', async () => {
        const view = await createWrapper({
            item: item({ name: 'Austria special', assignedCount: 0, keptLandingPageCount: 2, unused: false }),
        });

        expect(view.text('landing-pages').exists()).toBe(false);
        expect(view.text('kept-landing-pages').text()).toBe(
            `${SNIPPETS}.keptLandingPages {"name":"Austria special","count":2}`,
        );
        expect(view.buttons()).toEqual([
            'global.default.cancel',
            'global.default.delete',
        ]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('deletes the item after the merchant confirms, and tells it', async () => {
        const view = await createWrapper({ item: item({}) });

        await view.click('confirm');

        expect(view.overviewService.delete).toHaveBeenCalledWith('layout-1', 0);
        expect(view.notify).toHaveBeenCalledWith(
            expect.objectContaining({ variant: 'success', message: `${SNIPPETS}.deleted {"name":"Black Week"}` }),
        );
        expect(view.wrapper.emitted('deleted')).toEqual([['layout-1']]);
    });

    /**
     * The server deletes a page only with the number of landing pages the modal names, and a template without a check.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('sends the number of landing pages it names with the delete of a page', async () => {
        const page = await createWrapper({ item: item({ assignedCount: 3 }) });
        await page.click('confirm');

        expect(page.overviewService.delete).toHaveBeenCalledWith('layout-1', 3);

        const template = await createWrapper({ item: item({ kind: 'product', usage: 4, assignedCount: 4 }) });
        await template.click('confirm');

        expect(template.overviewService.delete).toHaveBeenLastCalledWith('layout-1');
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('deletes nothing when the merchant cancels or closes the modal', async () => {
        const view = await createWrapper({ item: item({}) });

        await view.click('cancel');
        await view.wrapper.get('.modal-close').trigger('click');

        expect(view.wrapper.emitted('close')).toHaveLength(2);
        expect(view.overviewService.delete).not.toHaveBeenCalled();
    });

    /**
     * Escape, the backdrop and the close button of Meteor would hide the modal while the delete runs, and a failure
     * would then not be visible.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('cannot be closed while it deletes the item', async () => {
        const view = await createWrapper({ item: item({}) });
        let fail: (error: unknown) => void = () => {};
        view.overviewService.delete.mockReturnValueOnce(
            new Promise<void>((_resolve, reject) => {
                fail = reject;
            }),
        );

        expect(view.wrapper.get('.modal-root').attributes('data-closable')).toBe('true');

        await view.click('confirm');

        expect(view.wrapper.get('.modal-root').attributes('data-closable')).toBe('false');

        fail(serverError(500, 'FRAMEWORK__ERROR'));
        await flushPromises();

        expect(view.wrapper.get('.modal-root').attributes('data-closable')).toBe('true');
        expect(view.text('error').exists()).toBe(true);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it.each([
        [
            'a different user deleted the item',
            404,
            'CONTENT_SYSTEM__CONTENT_LAYOUT_NOT_FOUND',
            'sw-experience-studio.overview.itemMenu.notFound',
        ],
        [
            'the item became a default template',
            409,
            'CONTENT_SYSTEM__LAYOUT_IS_DEFAULT',
            `${SNIPPETS}.isDefault`,
        ],
        [
            'a different user changed the landing pages of the page',
            409,
            'CONTENT_SYSTEM__LAYOUT_LANDING_PAGES_CHANGED',
            `${SNIPPETS}.landingPagesChanged`,
        ],
    ])('says so and shows the current list when %s', async (_, status, code, snippet) => {
        const view = await createWrapper({ item: item({}) });
        view.overviewService.delete.mockRejectedValueOnce(serverError(status, code));

        await view.click('confirm');

        expect(view.notify).toHaveBeenCalledWith(
            expect.objectContaining({ variant: 'warning', message: `${snippet} {"name":"Black Week"}` }),
        );
        expect(view.wrapper.emitted('items-changed')).toHaveLength(1);
        expect(view.wrapper.emitted('deleted')).toBeUndefined();
    });

    /**
     * The server refuses the delete of a landing page that the Overview did not create with the page, when the role does
     * not allow to delete landing pages.
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('tells that the role does not allow to delete a landing page that the delete removes @spec:ES-MANAGE-054', async () => {
        const view = await createWrapper({ item: item({ name: 'Spring special', assignedCount: 1, unused: false }) });
        view.overviewService.delete.mockRejectedValueOnce(serverError(403, 'FRAMEWORK__MISSING_PRIVILEGE_ERROR'));

        await view.click('confirm');

        expect(view.overviewService.delete).toHaveBeenCalledWith('layout-1', 1);
        expect(view.text('error').text()).toBe(`${SNIPPETS}.notAllowed {"name":"Spring special"}`);
        expect(view.wrapper.emitted('deleted')).toBeUndefined();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it.each([
        [
            'a missing permission',
            403,
            'FRAMEWORK__MISSING_PRIVILEGE_ERROR',
            'notAllowed',
        ],
        [
            'any other failure',
            500,
            'FRAMEWORK__WRITE_ERROR',
            'failed',
        ],
    ])('keeps the modal open with the reason after %s', async (_, status, code, snippet) => {
        const view = await createWrapper({ item: item({}) });
        view.overviewService.delete.mockRejectedValueOnce(serverError(status, code));

        await view.click('confirm');

        expect(view.text('error').text()).toBe(`${SNIPPETS}.${snippet} {"name":"Black Week"}`);
        expect(view.wrapper.emitted('deleted')).toBeUndefined();
        expect(view.wrapper.emitted('items-changed')).toBeUndefined();
        expect(view.wrapper.emitted('close')).toBeUndefined();
    });
});
