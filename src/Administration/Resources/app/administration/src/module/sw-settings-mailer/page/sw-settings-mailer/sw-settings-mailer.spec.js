/**
 * @sw-package after-sales
 */
import { mount } from '@vue/test-utils';

describe('src/module/sw-settings-mailer/page/sw-settings-mailer', () => {
    const createSettingsMailer = async function createSettingsMailer(emailAgent = null) {
        return mount(
            await wrapTestComponent('sw-settings-mailer', {
                sync: true,
            }),
            {
                global: {
                    renderStubDefaultSlot: true,
                    stubs: {
                        'sw-page': {
                            template: '<div><slot name="content"></slot></div>',
                        },
                        'sw-button-process': true,
                        'sw-skeleton': true,
                        'sw-select-field': true,
                        'sw-settings-mailer-smtp': true,
                        'sw-card-view': true,
                    },
                    provide: {
                        systemConfigApiService: {
                            getValues: () =>
                                Promise.resolve({
                                    'core.mailerSettings.emailAgent': emailAgent,
                                    'core.mailerSettings.host': null,
                                    'core.mailerSettings.port': null,
                                    'core.mailerSettings.username': null,
                                    'core.mailerSettings.password': null,
                                    'core.mailerSettings.encryption': 'null',
                                    'core.mailerSettings.senderAddress': null,
                                    'core.mailerSettings.deliveryAddress': null,
                                    'core.mailerSettings.disableDelivery': false,
                                }),
                            saveValues: () => Promise.resolve(),
                        },
                    },
                },
            },
        );
    };

    it('should load the mailerSettings on creation', async () => {
        const settingsMailer = await createSettingsMailer();
        const spyLoadMailer = jest.spyOn(settingsMailer.vm, 'loadMailerSettings');

        await settingsMailer.vm.createdComponent();

        expect(spyLoadMailer).toHaveBeenCalled();
    });

    it('should assign the loaded mailerSettings', async () => {
        const settingsMailer = await createSettingsMailer();
        await flushPromises();

        const expectedMailerSettings = {
            'core.mailerSettings.emailAgent': 'local',
            'core.mailerSettings.host': 'shopware.com',
            'core.mailerSettings.port': 321,
            'core.mailerSettings.username': 'Mad max',
            'core.mailerSettings.password': 'verySafe123',
            'core.mailerSettings.encryption': 'md5',
            'core.mailerSettings.senderAddress': 'sender@address.com',
            'core.mailerSettings.deliveryAddress': 'delivery@address.com',
            'core.mailerSettings.disableDelivery': true,
        };

        settingsMailer.vm.systemConfigApiService.getValues = () => Promise.resolve(expectedMailerSettings);

        await settingsMailer.vm.createdComponent();
        expect(settingsMailer.vm.mailerSettings).toEqual(expectedMailerSettings);
    });

    it('should call the saveValues function', async () => {
        const settingsMailer = await createSettingsMailer();
        const spySaveValues = jest.spyOn(settingsMailer.vm.systemConfigApiService, 'saveValues');

        const expectedMailerSettings = {
            'core.mailerSettings.emailAgent': 'smtp',
            'core.mailerSettings.host': 'shopware.com',
            'core.mailerSettings.port': 321,
            'core.mailerSettings.username': 'Mad max',
            'core.mailerSettings.password': 'verySafe123',
            'core.mailerSettings.encryption': 'md5',
            'core.mailerSettings.senderAddress': 'sender@address.com',
            'core.mailerSettings.deliveryAddress': 'delivery@address.com',
            'core.mailerSettings.disableDelivery': true,
        };

        settingsMailer.vm.systemConfigApiService.getValues = () => Promise.resolve(expectedMailerSettings);
        await settingsMailer.vm.createdComponent();

        expect(spySaveValues).not.toHaveBeenCalledWith(expectedMailerSettings);
        await settingsMailer.vm.saveMailerSettings();
        expect(spySaveValues).toHaveBeenCalledWith(expectedMailerSettings);
    });

    it('should throw smtp configuration errors', async () => {
        const wrapper = await createSettingsMailer('smtp');
        await flushPromises();

        expect(wrapper.vm.smtpHostError).toBeNull();
        expect(wrapper.vm.smtpPortError).toBeNull();

        wrapper.vm.createNotificationError = jest.fn();

        wrapper.vm.saveMailerSettings();
        await flushPromises();

        expect(wrapper.vm.smtpHostError).toBeTruthy();
        expect(wrapper.vm.smtpPortError).toBeTruthy();
        expect(wrapper.vm.createNotificationError).toHaveBeenCalledTimes(1);
    });

    it('should reset smtp host error', async () => {
        const wrapper = await createSettingsMailer();
        wrapper.vm.smtpHostError = { detail: 'FooBar' };
        expect(wrapper.vm.smtpHostError).toStrictEqual({ detail: 'FooBar' });

        wrapper.vm.resetSmtpHostError();

        expect(wrapper.vm.smtpHostError).toBeNull();
    });

    it('should reset smtp port error', async () => {
        const wrapper = await createSettingsMailer();
        wrapper.vm.smtpPortError = { detail: 'FooBar' };
        expect(wrapper.vm.smtpPortError).toStrictEqual({ detail: 'FooBar' });

        wrapper.vm.resetSmtpPortError();

        expect(wrapper.vm.smtpPortError).toBeNull();
    });

    /**
     * Hidden SMTP settings persisted after switching the email agent to local.
     * @regression
     * @see https://github.com/shopware/shopware/pull/5228
     */
    it('should reset mailer settings when submitting as emailAgent local', async () => {
        const wrapper = await createSettingsMailer();

        await wrapper.setData({
            mailerSettings: {
                'core.mailerSettings.emailAgent': 'local',
                'core.mailerSettings.host': 'smtp.shopware.com',
                'core.mailerSettings.port': 465,
                'core.mailerSettings.username': 'smtp',
                'core.mailerSettings.password': 'smtp',
                'core.mailerSettings.encryption': 'ssl',
                'core.mailerSettings.senderAddress': 'test@example.com',
                'core.mailerSettings.deliveryAddress': 'info@test.de',
                'core.mailerSettings.sendMailOptions': '-t -i',
            },
        });

        const spySaveValues = jest.spyOn(wrapper.vm.systemConfigApiService, 'saveValues');

        wrapper.vm.saveMailerSettings();

        expect(spySaveValues).toHaveBeenCalledWith({
            'core.mailerSettings.emailAgent': 'local',
            'core.mailerSettings.host': null,
            'core.mailerSettings.port': null,
            'core.mailerSettings.username': null,
            'core.mailerSettings.password': null,
            'core.mailerSettings.encryption': 'null',
            'core.mailerSettings.senderAddress': null,
            'core.mailerSettings.deliveryAddress': null,
            'core.mailerSettings.disableDelivery': false,
            'core.mailerSettings.sendMailOptions': '-t -i',
        });
    });

    /**
     * Delivery could not be disabled when the local mail agent was selected.
     * @regression
     * @see https://github.com/shopware/shopware/issues/6983
     */
    it('should be possible to set disableDelivery to true', async () => {
        const wrapper = await createSettingsMailer();

        await wrapper.setData({
            mailerSettings: {
                'core.mailerSettings.emailAgent': 'local',
                'core.mailerSettings.sendMailOptions': '-bs',
                'core.mailerSettings.disableDelivery': true,
            },
        });

        const spySaveValues = jest.spyOn(wrapper.vm.systemConfigApiService, 'saveValues');

        wrapper.vm.saveMailerSettings();

        expect(spySaveValues).toHaveBeenCalledWith({
            'core.mailerSettings.emailAgent': 'local',
            'core.mailerSettings.host': null,
            'core.mailerSettings.port': null,
            'core.mailerSettings.username': null,
            'core.mailerSettings.password': null,
            'core.mailerSettings.encryption': 'null',
            'core.mailerSettings.senderAddress': null,
            'core.mailerSettings.deliveryAddress': null,
            'core.mailerSettings.disableDelivery': true,
            'core.mailerSettings.sendMailOptions': '-bs',
        });
    });

    it('should display and allow selection of email sendmail options', async () => {
        const wrapper = await createSettingsMailer();

        await wrapper.setData({
            mailerSettings: {
                'core.mailerSettings.emailAgent': 'local',
                'core.mailerSettings.sendMailOptions': '-bs',
            },
        });

        const sendmailOptions = wrapper.getComponent('.sw-settings-mailer__radio-selection .mt-radio-group-root');
        expect(sendmailOptions.findAll('.mt-radio-group-item__label').map((label) => label.text())).toEqual([
            'sw-settings-mailer.sendmail.sync',
            'sw-settings-mailer.sendmail.async',
        ]);
        expect(wrapper.get('#sw-settings-mailer__sendmail-option-0').element.checked).toBe(true);

        const asyncOption = wrapper.get('#sw-settings-mailer__sendmail-option-1');
        await asyncOption.trigger('click');
        await asyncOption.trigger('change');

        expect(sendmailOptions.props('modelValue')).toBe('-t -i');
    });

    it('should hide the sendmail options for other email agents', async () => {
        const wrapper = await createSettingsMailer();

        await wrapper.setData({
            mailerSettings: {
                'core.mailerSettings.emailAgent': 'smtp',
            },
        });

        expect(wrapper.find('#sw-settings-mailer__sendmail-option-0').exists()).toBe(false);
    });
});
