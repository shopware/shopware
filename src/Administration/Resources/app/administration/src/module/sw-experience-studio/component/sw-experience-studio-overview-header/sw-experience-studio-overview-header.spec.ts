/**
 * @sw-package discovery
 */
import { shallowMount } from '@vue/test-utils';
import type { ContentSystemLayoutOverviewWorkspace } from 'src/core/service/api/content-system-layout-overview.api.service';

const spring: ContentSystemLayoutOverviewWorkspace = {
    id: 'spring',
    name: 'Spring collection 2027',
    itemCount: 2,
    createdAt: '2026-11-20T09:00:00.000+00:00',
    createdBy: { id: 'tobias', name: 'Tobias van Keller', avatarUrl: null },
};

async function createWrapper(props: Record<string, unknown> = {}) {
    const wrapper = shallowMount(await wrapTestComponent('sw-experience-studio-overview-header', { sync: true }), {
        props: {
            headingId: 'overview-heading',
            heading: 'Product pages',
            count: 3,
            createLabel: 'Create product page',
            ...props,
        },
        global: {
            mocks: {
                $t: (key: string, values?: Record<string, unknown>) => (values ? `${key} ${JSON.stringify(values)}` : key),
            },
            stubs: {
                'mt-text': { props: ['as'], template: '<component :is="as"><slot /></component>' },
                'mt-button': { template: '<button type="button"><slot /></button>' },
                'mt-avatar': {
                    props: [
                        'firstName',
                        'lastName',
                        'imageUrl',
                    ],
                    template: '<span class="avatar-stub" :data-image="imageUrl">{{ firstName }}|{{ lastName }}</span>',
                },
            },
        },
    });

    const find = (element: string) => wrapper.find(`.sw-experience-studio-overview-header__${element}`);

    return { wrapper, find };
}

describe('module/sw-experience-studio/component/sw-experience-studio-overview-header', () => {
    /**
     * The id names the list for the region around it.
     * @characterization
     */
    it('shows the heading with the number of items under the given id', async () => {
        const { wrapper } = await createWrapper();
        const heading = wrapper.get('h2');

        expect(heading.attributes('id')).toBe('overview-heading');
        expect(heading.text()).toBe('Product pages (3)');
    });

    /** @characterization */
    it('emits the creation with the create button', async () => {
        const { wrapper, find } = await createWrapper({ allowCreate: true });

        expect(find('create').text()).toBe('Create product page');

        await find('create').trigger('click');

        expect(wrapper.emitted('create')).toHaveLength(1);
    });

    /** @characterization */
    it('has no create button without allowCreate', async () => {
        const { find } = await createWrapper();

        expect(find('create').exists()).toBe(false);
    });

    /**
     * The avatar gets the first word of the name as the first name and the rest as the last name.
     * @characterization
     */
    it('names the creator of the workspace', async () => {
        const { wrapper, find } = await createWrapper({ workspace: spring });

        expect(find('creator').text()).toBe(
            'sw-experience-studio.overview.workspace.createdBy {"name":"Tobias van Keller"}',
        );
        expect(wrapper.get('.avatar-stub').text()).toBe('Tobias|van Keller');
        expect(wrapper.get('.avatar-stub').attributes('data-image')).toBeUndefined();
    });

    /** @characterization */
    it('emits the id of the workspace with the button that opens it', async () => {
        const { wrapper, find } = await createWrapper({ workspace: { ...spring, createdBy: null } });

        expect(find('subline').exists()).toBe(false);

        await find('open-workspace').trigger('click');

        expect(wrapper.emitted('open-workspace')).toEqual([['spring']]);
    });

    /** @characterization */
    it('has no creator and no button to open a workspace without a workspace', async () => {
        const { find } = await createWrapper();

        expect(find('subline').exists()).toBe(false);
        expect(find('open-workspace').exists()).toBe(false);
    });
});
