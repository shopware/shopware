/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';

type SalesChannelFixture = {
    id: string;
    salesChannelFiles: { fileName: string }[];
};

async function createWrapper(search: jest.Mock) {
    const wrapper = mount(await wrapTestComponent('sw-first-run-wizard-ai-discoverability', { sync: true }), {
        global: {
            provide: {
                repositoryFactory: {
                    create: () => ({ search }),
                },
            },
        },
    });
    await flushPromises();

    return wrapper;
}

function searchResolving(salesChannels: SalesChannelFixture[]): jest.Mock {
    return jest.fn(() => Promise.resolve(salesChannels));
}

describe('src/module/sw-first-run-wizard/component/sw-first-run-wizard-ai-discoverability', () => {
    /** @characterization */
    it('should render the option ticked', async () => {
        const wrapper = await createWrapper(searchResolving([{ id: 'storefront', salesChannelFiles: [] }]));

        const checkbox = wrapper.find('.sw-first-run-wizard-ai-discoverability__checkbox input');

        expect((checkbox.element as HTMLInputElement).checked).toBe(true);
        expect(wrapper.emitted('loaded')).toHaveLength(1);
    });

    /** @characterization */
    it('should link to the agentic files documentation in a new tab', async () => {
        const wrapper = await createWrapper(searchResolving([{ id: 'storefront', salesChannelFiles: [] }]));

        const link = wrapper.find('.sw-first-run-wizard-ai-discoverability__link');

        expect(link.text()).toBe('sw-first-run-wizard.defaults.aiDiscoverability.linkLabel');
        expect(link.attributes('href')).toBe('sw-first-run-wizard.defaults.aiDiscoverability.linkUrl');
        expect(link.attributes('target')).toBe('_blank');
    });

    /** @characterization */
    it('should search storefront and headless sales channels with their agentic files', async () => {
        const search = searchResolving([]);
        await createWrapper(search);

        const criteria = (search.mock.calls[0] as [InstanceType<typeof Shopware.Data.Criteria>])[0];

        expect(criteria.filters).toEqual([
            {
                type: 'equalsAny',
                field: 'typeId',
                value: [
                    Shopware.Defaults.storefrontSalesChannelTypeId,
                    Shopware.Defaults.apiSalesChannelTypeId,
                ].join('|'),
            },
        ]);
        expect(criteria.getAssociation('salesChannelFiles').filters).toEqual([
            { type: 'equals', field: 'fileFamily', value: 'agentic' },
        ]);
    });

    /** @characterization */
    it('should not render without matching sales channels', async () => {
        const wrapper = await createWrapper(searchResolving([]));

        expect(wrapper.find('.sw-first-run-wizard-ai-discoverability').exists()).toBe(false);
        expect(wrapper.emitted('loaded')).toHaveLength(1);
    });

    /** @characterization */
    it('should hide the option, notify and still report loaded when loading fails', async () => {
        const createNotification = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');

        const wrapper = await createWrapper(jest.fn(() => Promise.reject(new Error('load failed'))));

        expect(wrapper.find('.sw-first-run-wizard-ai-discoverability').exists()).toBe(false);
        expect(wrapper.emitted('loaded')).toHaveLength(1);
        expect(createNotification).toHaveBeenCalledWith(
            expect.objectContaining({
                message: 'sw-first-run-wizard.defaults.aiDiscoverability.messageLoadError',
                variant: 'error',
            }),
        );
    });
});
