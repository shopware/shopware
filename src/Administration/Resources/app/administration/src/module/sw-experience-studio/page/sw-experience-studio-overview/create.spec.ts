import { mount } from '@vue/test-utils';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';

const page: ContentSystemLayoutOverviewItem = {
    id: 'summer-sale',
    name: 'Summer sale',
    kind: 'landing_page',
    status: 'published',
    lastEditedAt: '2026-12-01T10:00:00.000+00:00',
    createdAt: '2026-11-01T09:00:00.000+00:00',
    usage: null,
    assignedCount: 1,
    unused: false,
    default: false,
    defaultSalesChannels: [],
};

async function createWrapper(view: string | null, privileges = ['experience_studio.creator']) {
    const router = { push: jest.fn(() => Promise.resolve()), replace: jest.fn(() => Promise.resolve()) };

    jest.spyOn(Shopware, 'Service').mockImplementation(((name: string) => {
        return {
            contentSystemLayoutOverviewService: { getItems: () => Promise.resolve([page]) },
            userConfigService: { search: () => Promise.resolve({ data: {} }), upsert: () => Promise.resolve() },
        }[name];
    }) as never);

    const wrapper = mount(await wrapTestComponent('sw-experience-studio-overview', { sync: true }), {
        global: {
            mocks: {
                $route: { name: 'sw.experience.studio.index', query: view === null ? {} : { view } },
                $router: router,
            },
            provide: { acl: { can: (privilege: string) => privileges.includes(privilege) } },
            stubs: {
                'sw-experience-studio-shell': { template: '<div><slot /></div>' },
                'sw-experience-studio-overview-create-modal': {
                    props: ['kind'],
                    emits: ['created', 'close'],
                    template:
                        '<div class="create-modal" :data-kind="String(kind)"><button class="created" @click="$emit(\'created\', \'new-layout\')"></button><button class="close" @click="$emit(\'close\')"></button></div>',
                },
                'mt-button': { template: '<button type="button"><slot /></button>' },
                'mt-text': { template: '<span><slot /></span>' },
                'mt-badge': true,
                'mt-icon': true,
                'mt-status-dot': true,
                'mt-loader': true,
                'mt-search': true,
                'mt-select': true,
                'mt-segmented-control': true,
                'mt-empty-state': true,
            },
        },
    });

    await flushPromises();

    return { wrapper, router };
}

/**
 * The create action of the Overview, see rule R2 of specs/content/experience-studio/layout-management.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/page/sw-experience-studio-overview create', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    const createButton = '.sw-experience-studio-overview__create';

    /** @behavior */
    it.each([
        ['landing_page', 'landing_page'],
        ['product', 'product'],
        ['category', 'category'],
        [null, 'null'],
    ])('creates an item of the kind of the view %s', async (view, kind) => {
        const { wrapper } = await createWrapper(view);

        expect(wrapper.find('.create-modal').exists()).toBe(false);

        await wrapper.get(createButton).trigger('click');

        expect(wrapper.get('.create-modal').attributes('data-kind')).toBe(kind);
    });

    /** @behavior */
    it('opens the new item in the editor', async () => {
        const { wrapper, router } = await createWrapper('landing_page');

        await wrapper.get(createButton).trigger('click');
        await wrapper.get('.create-modal .created').trigger('click');

        expect(wrapper.find('.create-modal').exists()).toBe(false);
        expect(router.push).toHaveBeenLastCalledWith({ name: 'sw.experience.studio.detail', params: { id: 'new-layout' } });
    });

    /** @behavior */
    it('creates nothing when the merchant cancels', async () => {
        const { wrapper, router } = await createWrapper('landing_page');

        await wrapper.get(createButton).trigger('click');
        await wrapper.get('.create-modal .close').trigger('click');

        expect(wrapper.find('.create-modal').exists()).toBe(false);
        expect(router.push).not.toHaveBeenCalled();
    });

    /** @behavior */
    it('shows no create action without the creator role', async () => {
        const { wrapper } = await createWrapper(null, ['experience_studio.viewer']);

        expect(wrapper.find(createButton).exists()).toBe(false);
    });
});
