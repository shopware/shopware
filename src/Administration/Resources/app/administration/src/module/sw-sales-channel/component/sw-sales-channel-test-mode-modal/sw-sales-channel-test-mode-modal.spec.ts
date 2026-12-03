/**
 * @sw-package checkout
 */
import { mount, type VueWrapper } from '@vue/test-utils';
import type { TestSession } from '../../service/test-session.api.service';

type SubmittedForm = {
    action: string;
    method: string;
    target: string;
    rel: string | null;
    isConnected: boolean;
    hiddenFields: Record<string, string>;
};

function minutesFromNow(minutes: number): string {
    return new Date(Date.now() + minutes * 60_000).toISOString();
}

function testSession(overrides: Partial<TestSession> = {}): TestSession {
    return {
        token: 'test-session-token',
        expiresAt: minutesFromNow(15),
        salesChannelId: 'sales-channel-id',
        domains: [
            { id: 'domain-en', url: 'https://shop.test/en', startUrl: 'https://shop.test/en/test-session/start' },
            { id: 'domain-de', url: 'https://shop.test/de', startUrl: 'https://shop.test/de/test-session/start' },
        ],
        ...overrides,
    };
}

type DomainEntity = {
    id: string;
    language?: { name: string };
    currency?: { name: string; translated?: { name: string } };
};

const SAVED_DOMAINS: DomainEntity[] = [
    { id: 'domain-en', language: { name: 'English' }, currency: { name: 'Euro', translated: { name: 'Euro' } } },
    { id: 'domain-de', language: { name: 'Deutsch' }, currency: { name: 'Euro', translated: { name: 'Euro' } } },
];

type WrapperOptions = {
    domainCount?: number;
    // the domains of the sales channel as edited in the detail page
    domains?: DomainEntity[];
    // the domains of the saved sales channel
    savedDomains?: DomainEntity[];
    isSavedActive?: boolean;
    isSavedInMaintenance?: boolean;
    isInMaintenance?: boolean;
    cachedTestSession?: TestSession | null;
    create?: jest.Mock;
};

async function createWrapper({
    domainCount = 2,
    domains = SAVED_DOMAINS.slice(0, domainCount),
    savedDomains = domains,
    isSavedActive = true,
    isSavedInMaintenance = false,
    isInMaintenance = false,
    cachedTestSession = null,
    create = jest.fn().mockResolvedValue(testSession()),
}: WrapperOptions = {}) {
    const salesChannel = {
        id: 'sales-channel-id',
        name: 'Storefront',
        translated: { name: 'Storefront' },
        active: true,
        maintenance: isInMaintenance,
        domains,
        getOrigin: () => ({ active: isSavedActive, maintenance: isSavedInMaintenance, domains: savedDomains }),
    };

    const wrapper = mount(await wrapTestComponent('sw-sales-channel-test-mode-modal', { sync: true }), {
        props: {
            salesChannel: salesChannel as unknown as Entity<'sales_channel'>,
            testSession: cachedTestSession,
        },
        global: {
            stubs: {
                'mt-modal-root': {
                    name: 'mt-modal-root',
                    props: ['isOpen'],
                    emits: ['change'],
                    template:
                        '<div v-if="isOpen"><slot /><button class="mt-modal-root__open" @click="$emit(\'change\', true)" /><button class="mt-modal-root__dismiss" @click="$emit(\'change\', false)" /></div>',
                },
                'mt-modal': {
                    name: 'mt-modal',
                    props: ['title', 'subtitle'],
                    template: '<div><slot /><slot name="footer" /></div>',
                },
                'mt-modal-close': {
                    template: '<button class="mt-modal-close"><slot /></button>',
                },
                'mt-loader': true,
            },
            mocks: {
                $t: (key: string, params?: Record<string, string>) => [key, ...Object.values(params ?? {})].join(' '),
            },
            provide: {
                testSessionApiService: { create },
            },
        },
    });
    await flushPromises();

    return { wrapper, create };
}

function spyOnFormSubmit(): SubmittedForm[] {
    const submittedForms: SubmittedForm[] = [];

    jest.spyOn(HTMLFormElement.prototype, 'submit').mockImplementation(function submit(this: HTMLFormElement) {
        const inputs = Array.from(this.querySelectorAll('input'));

        submittedForms.push({
            action: this.action,
            method: this.method,
            target: this.target,
            rel: this.getAttribute('rel'),
            isConnected: this.isConnected,
            hiddenFields: Object.fromEntries(
                inputs.filter((input) => input.type === 'hidden').map((input) => [input.name, input.value]),
            ),
        });
    });

    return submittedForms;
}

function domainUrls(wrapper: VueWrapper): string[] {
    return wrapper.findAll('.sw-sales-channel-test-mode-modal__domain-url').map((url) => url.text());
}

function domainLabels(wrapper: VueWrapper): string[] {
    return wrapper.findAll('.sw-sales-channel-test-mode-modal__domain').map((domain) => {
        const label = domain.find('.sw-sales-channel-test-mode-modal__domain-label');

        return label.exists() ? label.text() : '';
    });
}

async function openDomain(wrapper: VueWrapper, index: number): Promise<void> {
    await wrapper.findAll('.sw-sales-channel-test-mode-modal__domain')[index].trigger('click');
    await flushPromises();
}

function submittedTokens(submittedForms: SubmittedForm[]): string[] {
    return submittedForms.map(({ hiddenFields }) => hiddenFields.token);
}

describe('src/module/sw-sales-channel/component/sw-sales-channel-test-mode-modal', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    /**
     * An admin action issues a token for the sales channel and a start URL per domain.
     * @behavior
     * @see adr/2026-10-29-make-test-orders-a-core-order-property.md
     */
    it('creates a test session for the sales channel and lists its domains', async () => {
        const session = testSession();
        const { wrapper, create } = await createWrapper({ create: jest.fn().mockResolvedValue(session) });

        expect(create).toHaveBeenCalledTimes(1);
        expect(create).toHaveBeenCalledWith('sales-channel-id');
        expect(domainUrls(wrapper)).toEqual(['https://shop.test/en', 'https://shop.test/de']);
        expect(wrapper.findComponent({ name: 'mt-modal' }).props('subtitle')).toBe('Storefront');
        expect(wrapper.emitted('update:testSession')).toEqual([[session]]);
        expect(wrapper.find('.sw-sales-channel-test-mode-modal__no-domains').exists()).toBe(false);
    });

    /** @characterization */
    it('warns above the domains that payments are real unless the payment provider supports test orders', async () => {
        const { wrapper } = await createWrapper();

        expect(wrapper.find('.sw-sales-channel-test-mode-modal__payments').text()).toBe(
            'sw-sales-channel.detail.testMode.modal.infoPayments',
        );
    });

    /** @characterization */
    it('labels each domain with its language and currency, as the Domains card lists them', async () => {
        const { wrapper } = await createWrapper();

        expect(domainLabels(wrapper)).toEqual(['English · Euro', 'Deutsch · Euro']);
        expect(domainUrls(wrapper)).toEqual(['https://shop.test/en', 'https://shop.test/de']);
    });

    /** @characterization */
    it('labels a domain by its saved language and currency, which the opened domain uses, not by an unsaved edit', async () => {
        const { wrapper } = await createWrapper({
            domains: [
                { id: 'domain-en', language: { name: 'Français' }, currency: { name: 'Swiss franc' } },
                SAVED_DOMAINS[1],
            ],
            savedDomains: SAVED_DOMAINS,
        });

        expect(domainLabels(wrapper)).toEqual(['English · Euro', 'Deutsch · Euro']);
    });

    /** @characterization */
    it('shows only the URL of a domain that the saved sales channel does not list', async () => {
        const { wrapper } = await createWrapper({ savedDomains: [SAVED_DOMAINS[1]] });

        expect(domainLabels(wrapper)).toEqual(['', 'Deutsch · Euro']);
        expect(domainUrls(wrapper)).toEqual(['https://shop.test/en', 'https://shop.test/de']);
    });

    /**
     * The token travels in a form post to the start URL, never in a URL.
     * @behavior
     * @see adr/2026-10-29-make-test-orders-a-core-order-property.md
     */
    it('posts the token to the start URL of each opened domain in a new tab', async () => {
        const submittedForms = spyOnFormSubmit();
        const { wrapper } = await createWrapper();

        await openDomain(wrapper, 1);
        await openDomain(wrapper, 0);

        expect(submittedForms).toEqual(
            ['https://shop.test/de/test-session/start', 'https://shop.test/en/test-session/start'].map((action) => ({
                action,
                method: 'post',
                target: '_blank',
                rel: 'noopener',
                isConnected: true,
                hiddenFields: { token: 'test-session-token' },
            })),
        );
        expect(document.querySelector('form')).toBeNull();
    });

    /** @characterization */
    it('shows until when the links are valid', async () => {
        const session = testSession();
        const { wrapper } = await createWrapper({ create: jest.fn().mockResolvedValue(session) });

        expect(wrapper.find('.sw-sales-channel-test-mode-modal__valid-until').text()).toBe(
            `sw-sales-channel.detail.testMode.modal.validUntil ${Shopware.Utils.format.date(session.expiresAt)}`,
        );
    });

    /** @characterization */
    it('reuses the test session of an earlier opening until it expires', async () => {
        const submittedForms = spyOnFormSubmit();
        const cachedTestSession = testSession({ token: 'cached-token' });
        const { wrapper, create } = await createWrapper({ cachedTestSession });

        await openDomain(wrapper, 0);

        expect(create).not.toHaveBeenCalled();
        expect(wrapper.emitted('update:testSession')).toBeUndefined();
        expect(submittedForms[0].hiddenFields).toEqual({ token: 'cached-token' });
    });

    /** @characterization */
    it('creates a new test session when the one of an earlier opening expires within a minute', async () => {
        const freshTestSession = testSession({ token: 'fresh-token' });
        const { wrapper, create } = await createWrapper({
            cachedTestSession: testSession({ token: 'expiring-token', expiresAt: minutesFromNow(0.5) }),
            create: jest.fn().mockResolvedValue(freshTestSession),
        });

        expect(create).toHaveBeenCalledTimes(1);
        expect(wrapper.emitted('update:testSession')).toEqual([[freshTestSession]]);
    });

    /** @characterization */
    it('creates a new test session when the one of an earlier opening has expired', async () => {
        const submittedForms = spyOnFormSubmit();
        const freshTestSession = testSession({ token: 'fresh-token' });
        const { wrapper, create } = await createWrapper({
            cachedTestSession: testSession({ token: 'expired-token', expiresAt: minutesFromNow(-1) }),
            create: jest.fn().mockResolvedValue(freshTestSession),
        });

        await openDomain(wrapper, 0);

        expect(create).toHaveBeenCalledTimes(1);
        expect(wrapper.emitted('update:testSession')).toEqual([[freshTestSession]]);
        expect(submittedForms[0].hiddenFields).toEqual({ token: 'fresh-token' });
    });

    /** @characterization */
    it('renews an expired test session instead of opening the domain, which opens with the new one on the next click', async () => {
        const submittedForms = spyOnFormSubmit();
        const notificationSpy = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
        const now = Date.now();
        const renewedTestSession = testSession({ token: 'renewed-token', expiresAt: minutesFromNow(30) });
        const create = jest
            .fn()
            .mockResolvedValueOnce(testSession({ token: 'expired-token' }))
            .mockResolvedValueOnce(renewedTestSession);
        const { wrapper } = await createWrapper({ create });

        // The modal stays open past the expiry of its test session
        jest.spyOn(Date, 'now').mockReturnValue(now + 16 * 60_000);
        await openDomain(wrapper, 0);

        expect(submittedForms).toEqual([]);
        expect(create).toHaveBeenCalledTimes(2);
        expect(wrapper.emitted('update:testSession')?.[1]).toEqual([renewedTestSession]);
        expect(notificationSpy).toHaveBeenCalledWith(
            expect.objectContaining({
                variant: 'info',
                message: 'sw-sales-channel.detail.testMode.modal.notificationRenewed',
            }),
        );

        await openDomain(wrapper, 0);

        expect(create).toHaveBeenCalledTimes(2);
        expect(submittedTokens(submittedForms)).toEqual(['renewed-token']);
    });

    /** @characterization */
    it('opens the domain with a new test session that looks expired, because the browser clock is ahead', async () => {
        const submittedForms = spyOnFormSubmit();
        const create = jest.fn().mockResolvedValue(testSession({ token: 'new-token' }));
        const now = Date.now();
        jest.spyOn(Date, 'now').mockReturnValue(now + 60 * 60_000);
        const { wrapper } = await createWrapper({ create });

        await openDomain(wrapper, 0);

        expect(create).toHaveBeenCalledTimes(1);
        expect(submittedTokens(submittedForms)).toEqual(['new-token']);
    });

    /** @characterization */
    it('lets no domain be opened whose start URL is not a web URL', async () => {
        const submittedForms = spyOnFormSubmit();
        const domains = [
            { id: 'domain-web', url: 'https://shop.test', startUrl: 'https://shop.test/test-session/start' },
            {
                id: 'domain-script',
                url: 'javascript:alert(document.domain)//',
                startUrl: 'javascript:alert(document.domain)//test-session/start',
            },
            { id: 'domain-malformed', url: 'https://shop test', startUrl: 'https://shop test/test-session/start' },
        ];
        const { wrapper } = await createWrapper({ create: jest.fn().mockResolvedValue(testSession({ domains })) });

        const buttons = wrapper.findAll('.sw-sales-channel-test-mode-modal__domain');
        expect(buttons.map((button) => button.attributes('disabled'))).toEqual([undefined, '', '']);

        // A block override can render the buttons enabled, so the click handler refuses these start URLs as well
        buttons.forEach((button) => button.element.removeAttribute('disabled'));
        await openDomain(wrapper, 0);
        await openDomain(wrapper, 1);
        await openDomain(wrapper, 2);

        expect(submittedForms.map(({ action }) => action)).toEqual(['https://shop.test/test-session/start']);
    });

    /** @characterization */
    it('opens each domain with a button that names its URL', async () => {
        const { wrapper } = await createWrapper();

        const buttons = wrapper.findAll('.sw-sales-channel-test-mode-modal__domain');
        expect(buttons.map((button) => button.element.tagName)).toEqual(['BUTTON', 'BUTTON']);
        expect(buttons.map((button) => button.attributes('type'))).toEqual(['button', 'button']);
        expect(buttons.map((button) => button.find('.sw-sales-channel-test-mode-modal__domain-url').text())).toEqual([
            'https://shop.test/en',
            'https://shop.test/de',
        ]);
    });

    /** @characterization */
    it('shows a hint without creating a test session while the saved sales channel is inactive', async () => {
        const { wrapper, create } = await createWrapper({ isSavedActive: false });

        expect(create).not.toHaveBeenCalled();
        expect(wrapper.find('.sw-sales-channel-test-mode-modal__inactive').text()).toBe(
            'sw-sales-channel.detail.testMode.modal.infoInactive',
        );
        expect(wrapper.find('.sw-sales-channel-test-mode-modal__no-domains').exists()).toBe(false);
        expect(wrapper.find('.sw-sales-channel-test-mode-modal__payments').exists()).toBe(false);
    });

    /** @characterization */
    it('shows a hint without creating a test session when the sales channel has no domain', async () => {
        const { wrapper, create } = await createWrapper({ domainCount: 0 });

        expect(create).not.toHaveBeenCalled();
        expect(wrapper.find('.sw-sales-channel-test-mode-modal__no-domains').text()).toBe(
            'sw-sales-channel.detail.testMode.modal.infoNoDomains',
        );
        expect(wrapper.find('.sw-sales-channel-test-mode-modal__domain').exists()).toBe(false);
        expect(wrapper.find('.sw-sales-channel-test-mode-modal__payments').exists()).toBe(false);
    });

    /** @characterization */
    it('shows the no-domain hint when the sales channel has no saved domain', async () => {
        const { wrapper, create } = await createWrapper({
            create: jest.fn().mockResolvedValue(testSession({ domains: [] })),
        });

        expect(create).toHaveBeenCalledTimes(1);
        expect(wrapper.find('.sw-sales-channel-test-mode-modal__no-domains').exists()).toBe(true);
        expect(wrapper.find('.sw-sales-channel-test-mode-modal__valid-until').exists()).toBe(false);
    });

    /** @characterization */
    it('shows an error and no domains when the test session cannot be created', async () => {
        const notificationSpy = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
        const { wrapper } = await createWrapper({ create: jest.fn().mockRejectedValue(new Error('Forbidden')) });

        expect(notificationSpy).toHaveBeenCalledWith(
            expect.objectContaining({
                variant: 'error',
                message: 'sw-sales-channel.detail.testMode.modal.notificationError',
            }),
        );
        expect(wrapper.find('.sw-sales-channel-test-mode-modal__error').text()).toBe(
            'sw-sales-channel.detail.testMode.modal.errorCreateSession',
        );
        expect(wrapper.find('mt-loader-stub').exists()).toBe(false);
        expect(wrapper.find('.sw-sales-channel-test-mode-modal__domain').exists()).toBe(false);
        expect(wrapper.find('.sw-sales-channel-test-mode-modal__no-domains').exists()).toBe(false);
        expect(wrapper.find('.sw-sales-channel-test-mode-modal__payments').exists()).toBe(false);
        expect(wrapper.emitted('update:testSession')).toBeUndefined();
    });

    /** @characterization */
    it('keeps the domains of an expired test session listed when it cannot be renewed', async () => {
        const submittedForms = spyOnFormSubmit();
        const notificationSpy = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
        const now = Date.now();
        const create = jest
            .fn()
            .mockResolvedValueOnce(testSession({ token: 'expired-token' }))
            .mockRejectedValueOnce(new Error('Service unavailable'));
        const { wrapper } = await createWrapper({ create });

        jest.spyOn(Date, 'now').mockReturnValue(now + 16 * 60_000);
        await openDomain(wrapper, 0);

        expect(submittedForms).toEqual([]);
        expect(notificationSpy).toHaveBeenCalledWith(
            expect.objectContaining({
                variant: 'error',
                message: 'sw-sales-channel.detail.testMode.modal.notificationError',
            }),
        );
        expect(domainUrls(wrapper)).toEqual(['https://shop.test/en', 'https://shop.test/de']);
        expect(wrapper.find('.sw-sales-channel-test-mode-modal__error').exists()).toBe(false);
    });

    /** @characterization */
    it('hints that only IP addresses on the allowlist can open a sales channel in maintenance mode', async () => {
        const { wrapper, create } = await createWrapper({ isSavedInMaintenance: true, isInMaintenance: true });

        expect(create).toHaveBeenCalledTimes(1);
        expect(wrapper.find('.sw-sales-channel-test-mode-modal__maintenance').text()).toBe(
            'sw-sales-channel.detail.testMode.modal.infoMaintenance',
        );

        const buttons = wrapper.findAll('.sw-sales-channel-test-mode-modal__domain');
        expect(buttons.map((button) => button.attributes('disabled'))).toEqual([undefined, undefined]);
    });

    /** @characterization */
    it('shows only the inactive hint for an inactive sales channel in maintenance mode', async () => {
        const { wrapper } = await createWrapper({ isSavedActive: false, isSavedInMaintenance: true });

        expect(wrapper.find('.sw-sales-channel-test-mode-modal__inactive').exists()).toBe(true);
        expect(wrapper.find('.sw-sales-channel-test-mode-modal__maintenance').exists()).toBe(false);
    });

    /** @characterization */
    it('shows no maintenance hint while maintenance mode is switched on but not saved', async () => {
        const { wrapper } = await createWrapper({ isSavedInMaintenance: false, isInMaintenance: true });

        expect(wrapper.find('.sw-sales-channel-test-mode-modal__maintenance').exists()).toBe(false);
        expect(domainUrls(wrapper)).toEqual(['https://shop.test/en', 'https://shop.test/de']);
    });

    /** @characterization */
    it('emits modal-close only when the modal root closes', async () => {
        const { wrapper } = await createWrapper();

        await wrapper.find('.mt-modal-root__open').trigger('click');
        expect(wrapper.emitted('modal-close')).toBeUndefined();

        await wrapper.find('.mt-modal-root__dismiss').trigger('click');
        expect(wrapper.emitted('modal-close')).toHaveLength(1);
    });
});
