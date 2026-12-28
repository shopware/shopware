/**
 * @sw-package discovery
 */
import { flushPromises, shallowMount, type VueWrapper } from '@vue/test-utils';
import type CriteriaType from 'src/core/data/criteria.data';

const customerGroupRepository = {
    get: jest.fn<Promise<unknown>, [string, unknown, CriteriaType]>(() =>
        Promise.resolve({ id: 'group-1', registrationActive: true, isNew: () => false }),
    ),
};

describe('src/module/sw-settings-customer-group/page/sw-settings-customer-group-detail SEO URL lookup', () => {
    let wrapper: VueWrapper;

    afterEach(() => {
        wrapper.unmount();
    });

    /**
     * With the foreign key the database can use an index. The path info alone makes it read the whole seo_url table.
     * @characterization
     */
    it('should look up the registration URLs by the foreign key of the customer group', async () => {
        wrapper = shallowMount(await wrapTestComponent('sw-settings-customer-group-detail', { sync: true }), {
            props: { customerGroupId: 'group-1' },
            global: {
                provide: {
                    repositoryFactory: { create: () => customerGroupRepository },
                    customFieldDataProviderService: { getCustomFieldSets: () => Promise.resolve([]) },
                },
                stubs: {
                    'sw-page': { template: '<div><slot name="content" /></div>' },
                    'sw-card-view': { template: '<div><slot /></div>' },
                    'mt-card': { template: '<div><slot /></div>' },
                    'sw-entity-multi-select': {
                        name: 'sw-entity-multi-select',
                        props: ['criteria'],
                        template: '<div />',
                    },
                },
            },
        });
        await flushPromises();

        const customerGroupCriteria = customerGroupRepository.get.mock.lastCall![2];
        const salesChannelCriteria = wrapper
            .getComponent({ name: 'sw-entity-multi-select' })
            .props('criteria') as CriteriaType;

        [
            customerGroupCriteria.getAssociation('registrationSalesChannels'),
            salesChannelCriteria,
        ].forEach((criteria) => {
            expect(criteria.getAssociation('seoUrls').filters).toEqual([
                { type: 'equals', field: 'foreignKey', value: 'group-1' },
                { type: 'equals', field: 'pathInfo', value: '/customer-group-registration/group-1' },
                { type: 'equals', field: 'isCanonical', value: true },
            ]);
        });
    });
});
