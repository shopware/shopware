/**
 * @sw-package fundamentals@after-sales
 */
import { mount } from '@vue/test-utils';

async function createWrapper({
    salesChannels = [{ id: 'storefront', salesChannelFiles: [] }],
    saveFile = jest.fn((file) => Promise.resolve(file)),
    calls = [],
} = {}) {
    const salesChannelRepository = {
        search: jest.fn(() => Promise.resolve(salesChannels)),
    };
    const salesChannelFileRepository = {
        create: () => ({}),
        save: jest.fn(async (file) => {
            calls.push(`save ${file.fileName}`);
            await saveFile(file);

            salesChannels
                .find((salesChannel) => salesChannel.id === file.salesChannelId)
                .salesChannelFiles.push({ fileName: file.fileName });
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

    return { wrapper, salesChannelFileRepository };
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
                { id: 'headless', salesChannelFiles: [{ fileName: 'llms.txt' }] },
                { id: 'legacy', salesChannelFiles: [{ fileName: 'agents.md' }, { fileName: 'LLMS.txt' }] },
            ],
            calls,
        });

        await clickNext(wrapper);

        expect(calls[0]).toBe('save visibility');
        expect(salesChannelFileRepository.save.mock.calls.map(([file]) => file)).toEqual([
            { salesChannelId: 'storefront', fileFamily: 'agentic', fileName: 'llms.txt', enabled: true },
            { salesChannelId: 'storefront', fileFamily: 'agentic', fileName: 'AGENTS.md', enabled: true },
            { salesChannelId: 'headless', fileFamily: 'agentic', fileName: 'AGENTS.md', enabled: true },
        ]);
        expect(wrapper.emitted('frw-redirect')).toEqual([['sw.first.run.wizard.index.mailer.selection']]);
    });

    /** @characterization */
    it('should not create files when the option is unticked', async () => {
        const { wrapper, salesChannelFileRepository } = await createWrapper();

        await wrapper.find('.sw-first-run-wizard-ai-discoverability__checkbox input').setValue(false);
        await clickNext(wrapper);

        expect(salesChannelFileRepository.save).not.toHaveBeenCalled();
        expect(wrapper.emitted('frw-redirect')).toEqual([['sw.first.run.wizard.index.mailer.selection']]);
    });

    /** @characterization */
    it('should stay on the step and notify when creating the files fails', async () => {
        const createNotification = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
        const { wrapper } = await createWrapper({
            saveFile: () => Promise.reject(new Error('write failed')),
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
    it('should only create the files that are still missing when retrying after a partial failure', async () => {
        let failAgentsFile = true;
        const { wrapper, salesChannelFileRepository } = await createWrapper({
            saveFile: (file) => {
                if (file.fileName === 'AGENTS.md' && failAgentsFile) {
                    failAgentsFile = false;

                    return Promise.reject(new Error('write failed'));
                }

                return Promise.resolve(file);
            },
        });

        await clickNext(wrapper);
        await clickNext(wrapper);

        expect(salesChannelFileRepository.save.mock.calls.map(([file]) => file.fileName)).toEqual([
            'llms.txt',
            'AGENTS.md',
            'AGENTS.md',
        ]);
        expect(wrapper.emitted('frw-redirect')).toEqual([['sw.first.run.wizard.index.mailer.selection']]);
    });
});
