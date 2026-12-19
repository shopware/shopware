/**
 * @sw-package fundamentals@after-sales
 */
import { flushPromises, mount } from '@vue/test-utils';

type ButtonConfig = { key: string; action: string | (() => Promise<void>) };

const systemConfigApiService = {
    getValues: jest.fn(() =>
        Promise.resolve({
            'core.mailerSettings.emailAgent': 'local',
            'core.mailerSettings.sendMailOptions': '-bs',
        }),
    ),
    saveValues: jest.fn(() => Promise.resolve()),
};

async function createWrapper() {
    const wrapper = mount(await wrapTestComponent('sw-first-run-wizard-mailer-local', { sync: true }), {
        global: {
            stubs: {
                'mt-loader': true,
            },
            provide: {
                systemConfigApiService,
            },
        },
    });
    await flushPromises();

    return wrapper;
}

describe('module/sw-first-run-wizard/view/sw-first-run-wizard-mailer-local', () => {
    beforeAll(() => {
        if (Shopware.Store.get('context')) {
            Shopware.Store.unregister('context');
        }

        Shopware.Store.register({
            id: 'context',
            state: () => ({
                app: {
                    config: {
                        settings: {
                            disableExtensionManagement: false,
                        },
                    },
                },
            }),
        });
    });

    /** @characterization */
    it('should save the chosen sendmail option', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.get<HTMLInputElement>('#sw-first-run-wizard-mailer-local__option-0').element.checked).toBe(true);

        const asyncOption = wrapper.get('#sw-first-run-wizard-mailer-local__option-1');
        await asyncOption.trigger('click');
        await asyncOption.trigger('change');

        const buttons = wrapper.emitted<[ButtonConfig[]]>('buttons-update')?.at(-1)?.[0];
        const next = buttons?.find((button) => button.key === 'next')?.action as () => Promise<void>;
        await next();

        expect(systemConfigApiService.saveValues).toHaveBeenCalledWith({
            'core.mailerSettings.emailAgent': 'local',
            'core.mailerSettings.sendMailOptions': '-t -i',
        });
    });
});
