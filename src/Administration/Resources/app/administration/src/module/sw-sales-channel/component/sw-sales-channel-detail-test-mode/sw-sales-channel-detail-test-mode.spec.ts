/**
 * @sw-package checkout
 */
import { mount, type VueWrapper } from '@vue/test-utils';
import type { TestSession } from '../../service/test-session.api.service';

const FIFTEEN_MINUTES = 15 * 60_000;

function testSession(token: string, expiresAt: number): TestSession {
    return {
        token,
        expiresAt: new Date(expiresAt).toISOString(),
        salesChannelId: 'sales-channel-id',
        domains: [{ id: 'domain-id', url: 'https://shop.test', startUrl: 'https://shop.test/test-session/start' }],
    };
}

async function createWrapper({
    privileges = ['orders.create_test_orders'],
    create = jest.fn().mockResolvedValue(testSession('test-session-token', Date.now() + FIFTEEN_MINUTES)),
    // the domains as edited in the detail page, the saved sales channel always has one
    domains = [{ id: 'domain-id' }],
} = {}) {
    const wrapper = mount(await wrapTestComponent('sw-sales-channel-detail-test-mode', { sync: true }), {
        props: {
            salesChannel: {
                id: 'sales-channel-id',
                name: 'Storefront',
                domains,
                getOrigin: () => ({ active: true, domains: [{ id: 'domain-id' }] }),
            } as unknown as Entity<'sales_channel'>,
        },
        global: {
            stubs: {
                'mt-card': {
                    props: ['title'],
                    template: '<div class="mt-card"><slot name="avatar" /><slot /></div>',
                },
                'sw-sales-channel-test-mode-modal': await wrapTestComponent('sw-sales-channel-test-mode-modal', {
                    sync: true,
                }),
                'mt-modal-root': {
                    props: ['isOpen'],
                    emits: ['change'],
                    template:
                        '<div v-if="isOpen"><slot /><button class="mt-modal-root__dismiss" @click="$emit(\'change\', false)" /></div>',
                },
                'mt-modal': {
                    template: '<div><slot /><slot name="footer" /></div>',
                },
                'mt-modal-close': true,
                'mt-loader': true,
            },
            provide: {
                acl: { can: (privilege: string) => privileges.includes(privilege) },
                testSessionApiService: { create },
            },
        },
    });
    await flushPromises();

    return { wrapper, create };
}

function spyOnSubmittedTokens(): string[] {
    const tokens: string[] = [];

    jest.spyOn(HTMLFormElement.prototype, 'submit').mockImplementation(function submit(this: HTMLFormElement) {
        tokens.push(this.querySelector<HTMLInputElement>('input[name="token"]')?.value ?? '');
    });

    return tokens;
}

async function openModal(wrapper: VueWrapper): Promise<void> {
    await wrapper.find('.sw-sales-channel-detail-test-mode__button-open').trigger('click');
    await flushPromises();
}

async function closeModal(wrapper: VueWrapper): Promise<void> {
    await wrapper.find('.mt-modal-root__dismiss').trigger('click');
}

describe('src/module/sw-sales-channel/component/sw-sales-channel-detail-test-mode', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    /**
     * Test sessions need a dedicated permission.
     * @behavior
     * @see adr/2026-10-29-make-test-orders-a-core-order-property.md
     */
    describe('permission', () => {
        /** @behavior */
        it('disables the button with a hint without the permission to create test orders', async () => {
            const { wrapper } = await createWrapper({ privileges: [] });

            const button = wrapper.find('.sw-sales-channel-detail-test-mode__button-open');
            expect(button.attributes('disabled')).toBeDefined();
            expect(button.attributes('tooltip-mock-message')).toBe('sw-privileges.tooltip.warning');
            expect(button.attributes('tooltip-mock-disabled')).toBe('false');
        });

        /** @behavior */
        it('enables the button with the permission to create test orders', async () => {
            const { wrapper } = await createWrapper();

            const button = wrapper.find('.sw-sales-channel-detail-test-mode__button-open');
            expect(button.attributes('disabled')).toBeUndefined();
            expect(button.attributes('tooltip-mock-disabled')).toBe('true');
        });
    });

    /** @characterization */
    it('opens and closes the test mode modal of the sales channel', async () => {
        const { wrapper, create } = await createWrapper();

        expect(wrapper.find('.sw-sales-channel-test-mode-modal').exists()).toBe(false);

        await openModal(wrapper);

        expect(wrapper.find('.sw-sales-channel-test-mode-modal').exists()).toBe(true);
        expect(create).toHaveBeenCalledWith('sales-channel-id');

        await closeModal(wrapper);

        expect(wrapper.find('.sw-sales-channel-test-mode-modal').exists()).toBe(false);
    });

    /** @characterization */
    it('lists the saved domains in the modal while all domains are removed but not saved', async () => {
        const { wrapper, create } = await createWrapper({ domains: [] });

        await openModal(wrapper);

        expect(create).toHaveBeenCalledWith('sales-channel-id');
        expect(wrapper.findAll('.sw-sales-channel-test-mode-modal__domain')).toHaveLength(1);
        expect(wrapper.find('.sw-sales-channel-test-mode-modal__no-domains').exists()).toBe(false);
    });

    /** @characterization */
    it('reuses the test session when the modal opens again and creates a new one after it expired', async () => {
        const tokens = spyOnSubmittedTokens();
        const now = Date.now();
        const create = jest
            .fn()
            .mockResolvedValueOnce(testSession('first-token', now + FIFTEEN_MINUTES))
            .mockResolvedValueOnce(testSession('second-token', now + 2 * FIFTEEN_MINUTES));
        const { wrapper } = await createWrapper({ create });

        await openModal(wrapper);
        await closeModal(wrapper);
        await openModal(wrapper);
        await wrapper.find('.sw-sales-channel-test-mode-modal__domain').trigger('click');

        expect(create).toHaveBeenCalledTimes(1);

        const realNow = Date.now.bind(Date);
        jest.spyOn(Date, 'now').mockImplementation(() => realNow() + FIFTEEN_MINUTES + 60_000);

        await closeModal(wrapper);
        await openModal(wrapper);
        await wrapper.find('.sw-sales-channel-test-mode-modal__domain').trigger('click');

        expect(create).toHaveBeenCalledTimes(2);
        expect(tokens).toEqual(['first-token', 'second-token']);
    });
});
