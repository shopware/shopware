/**
 * @sw-package fundamentals@after-sales
 */
import { mount } from '@vue/test-utils';

async function createWrapper({
    salesChannels = [{ id: 'storefront', salesChannelFiles: [] }],
    syncFiles = jest.fn(() => Promise.resolve()),
    calls = [],
} = {}) {
    const salesChannelRepository = {
        search: jest.fn(() => Promise.resolve(JSON.parse(JSON.stringify(salesChannels)))),
    };
    const salesChannelFileRepository = {
        route: '/sales-channel-file',
        entityName: 'sales_channel_file',
        create: () => ({}),
        sync: jest.fn(async (files) => {
            const fileList = [...files];
            calls.push(`sync ${fileList.length} files`);
            await syncFiles(fileList);

            fileList.forEach((file) => {
                if (file.salesChannelId) {
                    salesChannels
                        .find((salesChannel) => salesChannel.id === file.salesChannelId)
                        .salesChannelFiles.push({ fileName: file.fileName, enabled: true });

                    return;
                }

                salesChannels
                    .flatMap((salesChannel) => salesChannel.salesChannelFiles)
                    .find((storedFile) => storedFile.fileName === file.fileName).enabled = true;
            });
        }),
    };

    const wrapper = mount(await wrapTestComponent('sw-first-run-wizard-defaults', { sync: true }), {
        global: {
            provide: {
                repositoryFactory: {
                    create: (entityName) => {
                        return entityName === 'sales_channel_file' ? salesChannelFileRepository : salesChannelRepository;
                    },
                },
            },
            stubs: {
                'sw-settings-listing-default-sales-channel': {
                    template: '<div class="sw-settings-listing-default-sales-channel"></div>',
                    methods: {
                        saveSalesChannelVisibilityConfig() {
                            calls.push('save visibility');
                        },
                    },
                },
                'sw-first-run-wizard-ai-discoverability': await wrapTestComponent('sw-first-run-wizard-ai-discoverability', {
                    sync: true,
                }),
            },
        },
    });
    await flushPromises();

    return { wrapper, salesChannelFileRepository, salesChannelRepository };
}

function nextButton(wrapper) {
    return wrapper
        .emitted('buttons-update')
        .at(-1)[0]
        .find((button) => button.key === 'next');
}

async function clickNext(wrapper) {
    await nextButton(wrapper).action();
    await flushPromises();
}

describe('src/module/sw-first-run-wizard/view/sw-first-run-wizard-defaults', () => {
    beforeEach(() => {
        Shopware.Store.get('context').app.firstRunWizard = true;
    });

    /** @characterization */
    it('should render the default sales channel title and the AI discoverability option', async () => {
        const { wrapper } = await createWrapper();

        expect(wrapper.find('.sw-first-run-wizard-defaults__title').text()).toBe(
            'sw-first-run-wizard.defaults.titleDefaultSalesChannel',
        );
        expect(wrapper.find('.sw-first-run-wizard-ai-discoverability').exists()).toBe(true);
        expect(nextButton(wrapper).disabled).toBe(false);
    });

    /** @characterization */
    it('should create the missing agentic files after saving the visibility and then redirect', async () => {
        const calls = [];
        const { wrapper, salesChannelFileRepository } = await createWrapper({
            salesChannels: [
                { id: 'storefront', salesChannelFiles: [] },
                { id: 'headless', salesChannelFiles: [{ fileName: 'llms.txt', enabled: true }] },
                {
                    id: 'legacy',
                    salesChannelFiles: [
                        { fileName: 'agents.md', enabled: true },
                        { fileName: 'LLMS.txt', enabled: true },
                    ],
                },
            ],
            calls,
        });

        await clickNext(wrapper);

        expect(calls).toEqual(['save visibility', 'sync 3 files']);
        expect([...salesChannelFileRepository.sync.mock.calls[0][0]]).toEqual([
            { salesChannelId: 'storefront', fileFamily: 'agentic', fileName: 'llms.txt', enabled: true },
            { salesChannelId: 'storefront', fileFamily: 'agentic', fileName: 'AGENTS.md', enabled: true },
            { salesChannelId: 'headless', fileFamily: 'agentic', fileName: 'AGENTS.md', enabled: true },
        ]);
        expect(wrapper.emitted('frw-redirect')).toEqual([['sw.first.run.wizard.index.mailer.selection']]);
    });

    /** @characterization */
    it('should switch on agentic files that a merchant switched off', async () => {
        const { wrapper, salesChannelFileRepository } = await createWrapper({
            salesChannels: [
                {
                    id: 'storefront',
                    salesChannelFiles: [
                        { fileName: 'llms.txt', enabled: false },
                        { fileName: 'robots.txt', enabled: false },
                        { fileName: 'AGENTS.md', enabled: true },
                    ],
                },
            ],
        });

        await clickNext(wrapper);

        expect([...salesChannelFileRepository.sync.mock.calls[0][0]]).toEqual([{ fileName: 'llms.txt', enabled: true }]);
        expect(wrapper.emitted('frw-redirect')).toEqual([['sw.first.run.wizard.index.mailer.selection']]);
    });

    /** @characterization */
    it('should not write files and still redirect when the wizard is opened again after the initial run', async () => {
        Shopware.Store.get('context').app.firstRunWizard = false;
        const { wrapper, salesChannelFileRepository } = await createWrapper();

        await clickNext(wrapper);

        expect(salesChannelFileRepository.sync).not.toHaveBeenCalled();
        expect(wrapper.emitted('frw-redirect')).toEqual([['sw.first.run.wizard.index.mailer.selection']]);
    });

    /** @characterization */
    it('should not create files when the option is unticked', async () => {
        const { wrapper, salesChannelFileRepository } = await createWrapper();

        await wrapper.find('.sw-first-run-wizard-ai-discoverability__checkbox input').setValue(false);
        await clickNext(wrapper);

        expect(salesChannelFileRepository.sync).not.toHaveBeenCalled();
        expect(wrapper.emitted('frw-redirect')).toEqual([['sw.first.run.wizard.index.mailer.selection']]);
    });

    /** @characterization */
    it('should not reload the sales channels after a successful save', async () => {
        const { wrapper, salesChannelRepository } = await createWrapper();

        await clickNext(wrapper);

        expect(salesChannelRepository.search).toHaveBeenCalledTimes(1);
        expect(wrapper.emitted('frw-redirect')).toEqual([['sw.first.run.wizard.index.mailer.selection']]);
    });

    /** @characterization */
    it('should not report a load error after a successful save', async () => {
        const { wrapper, salesChannelRepository } = await createWrapper();
        const createNotification = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
        createNotification.mockClear();
        salesChannelRepository.search.mockRejectedValue(new Error('load failed'));

        await clickNext(wrapper);

        expect(createNotification).not.toHaveBeenCalled();
        expect(wrapper.emitted('frw-redirect')).toEqual([['sw.first.run.wizard.index.mailer.selection']]);
    });

    /** @characterization */
    it('should stay on the step and notify when creating the files fails', async () => {
        const createNotification = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
        const { wrapper } = await createWrapper({
            syncFiles: () => Promise.reject(new Error('write failed')),
        });

        await clickNext(wrapper);

        expect(createNotification).toHaveBeenCalledWith(
            expect.objectContaining({
                message: 'sw-first-run-wizard.defaults.messageSaveError',
                variant: 'error',
            }),
        );
        expect(wrapper.emitted('frw-redirect')).toBeUndefined();
        expect(nextButton(wrapper).disabled).toBe(false);
    });

    /** @characterization */
    it('should switch on a switched-off file again when retrying after a failed request', async () => {
        let failFirstRequest = true;
        const { wrapper, salesChannelFileRepository } = await createWrapper({
            salesChannels: [
                {
                    id: 'storefront',
                    salesChannelFiles: [
                        { fileName: 'llms.txt', enabled: false },
                        { fileName: 'AGENTS.md', enabled: true },
                    ],
                },
            ],
            syncFiles: () => {
                if (failFirstRequest) {
                    failFirstRequest = false;

                    return Promise.reject(new Error('write failed'));
                }

                return Promise.resolve();
            },
        });

        await clickNext(wrapper);
        await clickNext(wrapper);

        expect(salesChannelFileRepository.sync).toHaveBeenCalledTimes(2);
        expect([...salesChannelFileRepository.sync.mock.calls[1][0]]).toEqual([{ fileName: 'llms.txt', enabled: true }]);
        expect(wrapper.emitted('frw-redirect')).toEqual([['sw.first.run.wizard.index.mailer.selection']]);
    });

    /** @characterization */
    it('should send all missing files again when retrying after a failed request', async () => {
        let failFirstRequest = true;
        const { wrapper, salesChannelFileRepository } = await createWrapper({
            syncFiles: () => {
                if (failFirstRequest) {
                    failFirstRequest = false;

                    return Promise.reject(new Error('write failed'));
                }

                return Promise.resolve();
            },
        });

        await clickNext(wrapper);
        await clickNext(wrapper);

        const syncedFileNames = salesChannelFileRepository.sync.mock.calls.map(([files]) => {
            return [...files].map((file) => file.fileName);
        });
        expect(syncedFileNames).toEqual([
            ['llms.txt', 'AGENTS.md'],
            ['llms.txt', 'AGENTS.md'],
        ]);
        expect(wrapper.emitted('frw-redirect')).toEqual([['sw.first.run.wizard.index.mailer.selection']]);
    });
});
