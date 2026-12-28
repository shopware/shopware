/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';

type SalesChannelFixture = {
    id: string;
    salesChannelFiles: { fileName: string; enabled?: boolean }[];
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
    beforeEach(() => {
        Shopware.Store.get('context').app.firstRunWizard = true;
    });

    /** @characterization */
    it('should render the option ticked', async () => {
        const wrapper = await createWrapper(searchResolving([{ id: 'storefront', salesChannelFiles: [] }]));

        const checkbox = wrapper.find('.sw-first-run-wizard-ai-discoverability__checkbox input');

        expect((checkbox.element as HTMLInputElement).checked).toBe(true);
        expect(wrapper.emitted('loaded')).toHaveLength(1);
    });

    /** @characterization */
    it('should keep the option editable during the initial run', async () => {
        const wrapper = await createWrapper(searchResolving([{ id: 'storefront', salesChannelFiles: [] }]));

        const checkbox = wrapper.find('.sw-first-run-wizard-ai-discoverability__checkbox input');

        expect(checkbox.attributes('disabled')).toBeUndefined();
        expect(wrapper.find('.sw-first-run-wizard-ai-discoverability__description').text()).toBe(
            'sw-first-run-wizard.defaults.aiDiscoverability.description',
        );
    });

    /** @characterization */
    it.each([
        {
            state: 'ticked when every sales channel has both files enabled',
            files: [
                { fileName: 'llms.txt', enabled: true },
                { fileName: 'agents.md', enabled: true },
            ],
            checked: true,
            description: 'descriptionActiveInAll',
        },
        {
            state: 'unticked when a file is switched off',
            files: [
                { fileName: 'llms.txt', enabled: false },
                { fileName: 'AGENTS.md', enabled: true },
            ],
            checked: false,
            description: 'descriptionInitialRunOnly',
        },
        {
            state: 'unticked when a file is missing',
            files: [],
            checked: false,
            description: 'descriptionInitialRunOnly',
        },
    ])('should disable the option after the initial run and show it $state', async ({ files, checked, description }) => {
        Shopware.Store.get('context').app.firstRunWizard = false;

        const wrapper = await createWrapper(searchResolving([{ id: 'storefront', salesChannelFiles: files }]));

        const checkbox = wrapper.find('.sw-first-run-wizard-ai-discoverability__checkbox input');

        expect(checkbox.attributes('disabled')).toBeDefined();
        expect((checkbox.element as HTMLInputElement).checked).toBe(checked);
        expect(wrapper.find('.sw-first-run-wizard-ai-discoverability__description').text()).toBe(
            `sw-first-run-wizard.defaults.aiDiscoverability.${description}`,
        );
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
