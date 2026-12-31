/**
 * @sw-package framework
 */
import { mount } from '@vue/test-utils';
import type { SystemCheck, SystemCheckResult } from '../../types';

function check(name: string, category: string, result: Partial<SystemCheckResult> | null, tags: string[] = []): SystemCheck {
    return {
        name,
        category,
        tags,
        ttl: 3600,
        result:
            result === null
                ? null
                : {
                      name,
                      status: 'OK',
                      healthy: true,
                      message: '',
                      extra: {},
                      checkedAt: '2026-11-24T10:00:00+00:00',
                      ...result,
                  },
    };
}

async function createWrapper(getChecks: jest.Mock, run = jest.fn(() => Promise.resolve()), query = {}) {
    const replace = jest.fn();

    const wrapper = mount(await wrapTestComponent('sw-settings-system-check-index', { sync: true }), {
        global: {
            provide: { systemCheckApiService: { getChecks, run } },
            mocks: { $route: { query }, $router: { replace } },
            stubs: {
                'sw-page': { template: '<div><slot name="content"></slot><slot name="sidebar"></slot></div>' },
                'sw-sidebar': { template: '<div><slot></slot></div>' },
                'sw-sidebar-item': { template: '<div><slot></slot></div>' },
                'sw-sidebar-collapse': { template: '<div><slot name="content"></slot></div>' },
                'mt-select': {
                    props: ['options'],
                    emits: ['update:modelValue'],
                    template:
                        '<select class="tag-filter" @change="$emit(\'update:modelValue\', $event.target.value)"><option v-for="option in options" :value="option.value">{{ option.label }}</option></select>',
                },
                'sw-card-view': { template: '<div><slot></slot></div>' },
                'mt-card': {
                    template: '<div><div class="card-header"><slot name="headerRight"></slot></div><slot></slot></div>',
                },
                'mt-banner': {
                    props: ['variant'],
                    template: '<div class="summary" :data-variant="variant"><slot></slot></div>',
                },
                'sw-settings-system-check-check-row': {
                    props: ['check', 'isRunning'],
                    emits: ['run'],
                    template:
                        '<button class="check-row" :data-name="check.name" :data-status="check.result?.status" :data-running="isRunning" @click="$emit(\'run\', check.name)"></button>',
                },
            },
        },
    });
    await flushPromises();

    return { wrapper, run, replace };
}

describe('module/sw-settings-system-check/page/sw-settings-system-check-index', () => {
    beforeEach(() => {
        jest.useFakeTimers();
        jest.setSystemTime(new Date('2026-11-24T10:30:00+00:00'));
    });

    afterEach(() => {
        jest.useRealTimers();
    });

    it('should group the checks and only open the ones that need attention', async () => {
        const { wrapper } = await createWrapper(
            jest.fn(() =>
                Promise.resolve([
                    check('AppUrlVerification', 'EXTERNAL', { status: 'ERROR', healthy: false }),
                    check('LocalesReadiness', 'FEATURE', {}),
                    check('SalesChannelsReadiness', 'FEATURE', null),
                    check('ProductListingReadiness', 'FEATURE', { status: 'SKIPPED', healthy: null }),
                ]),
            ),
        );

        expect(wrapper.findAll('.sw-settings-system-check-index__group-header').map((header) => header.text())).toEqual([
            'sw-settings-system-check.group.attention 1',
            'sw-settings-system-check.group.passed 1',
            'sw-settings-system-check.group.not-run 2',
        ]);
        expect(wrapper.findAll('.check-row').map((row) => row.attributes('data-name'))).toEqual(['AppUrlVerification']);
    });

    it.each([
        {
            state: 'every check passed',
            results: [{}, {}],
            variant: 'positive',
            message: 'sw-settings-system-check.summary.passed',
        },
        {
            state: 'every check passed, one with an outdated result',
            results: [{}, { checkedAt: '2026-11-24T08:00:00+00:00' }],
            variant: 'positive',
            message: 'sw-settings-system-check.summary.passed sw-settings-system-check.summary.outdated',
        },
        {
            state: 'a check failed',
            results: [{ status: 'ERROR' as const }, { status: 'WARNING' as const }],
            variant: 'critical',
            message: 'sw-settings-system-check.summary.attention',
        },
        {
            state: 'a check warns',
            results: [{ status: 'WARNING' as const }, null],
            variant: 'attention',
            message: 'sw-settings-system-check.summary.attention',
        },
        {
            state: 'a check never ran',
            results: [{}, null],
            variant: 'neutral',
            message: 'sw-settings-system-check.summary.not-run',
        },
    ])('should sum up the checks when $state', async ({ results, variant, message }) => {
        const { wrapper } = await createWrapper(
            jest.fn(() => Promise.resolve(results.map((result, index) => check(`Check${index}`, 'FEATURE', result)))),
        );

        const summary = wrapper.find('.summary');
        expect(summary.attributes('data-variant')).toBe(variant);
        expect(summary.text()).toBe(message);
    });

    it('should stop waiting for checks that never get a new result', async () => {
        const failing = check('AppUrlVerification', 'EXTERNAL', { status: 'ERROR', healthy: false });
        const getChecks = jest.fn(() => Promise.resolve([failing]));
        const { wrapper } = await createWrapper(getChecks);

        await wrapper.find('.check-row').trigger('click');
        await jest.advanceTimersByTimeAsync(2 * 60 * 1000 + 2000);

        expect(wrapper.find('.check-row').attributes('data-running')).toBe('false');

        const calls = getChecks.mock.calls.length;
        await jest.advanceTimersByTimeAsync(10000);
        expect(getChecks).toHaveBeenCalledTimes(calls);
    });

    it.each([
        {
            step: 'loading the checks',
            getChecks: jest.fn().mockRejectedValue(new Error()),
            run: jest.fn(() => Promise.resolve()),
        },
        {
            step: 'starting the checks',
            getChecks: jest.fn().mockResolvedValue([check('LocalesReadiness', 'FEATURE', null)]),
            run: jest.fn((): Promise<void> => Promise.reject(new Error())),
        },
        {
            step: 'polling the results',
            getChecks: jest
                .fn()
                .mockResolvedValueOnce([check('LocalesReadiness', 'FEATURE', null)])
                .mockRejectedValue(new Error()),
            run: jest.fn(() => Promise.resolve()),
        },
    ])('should report an error and stop polling when $step fails', async ({ getChecks, run }) => {
        const createNotification = jest.spyOn(Shopware.Store.get('notification'), 'createNotification');
        await createWrapper(getChecks, run);
        await jest.advanceTimersByTimeAsync(2000);

        expect(createNotification).toHaveBeenCalledWith({
            variant: 'critical',
            message: 'sw-settings-system-check.index.loading-error',
        });

        const calls = getChecks.mock.calls.length;
        await jest.advanceTimersByTimeAsync(10000);
        expect(getChecks).toHaveBeenCalledTimes(calls);
    });

    it('should show a check as running until its result is newer', async () => {
        const failing = check('AppUrlVerification', 'EXTERNAL', { status: 'ERROR', healthy: false });
        const getChecks = jest
            .fn()
            .mockResolvedValueOnce([failing])
            .mockResolvedValueOnce([failing])
            .mockResolvedValueOnce([
                check('AppUrlVerification', 'EXTERNAL', { checkedAt: '2026-11-24T11:00:00+00:00' }),
            ]);
        const { wrapper, run } = await createWrapper(getChecks);

        await wrapper.find('.check-row').trigger('click');
        await flushPromises();

        expect(run).toHaveBeenCalledWith(['AppUrlVerification']);
        expect(wrapper.find('.check-row').attributes('data-running')).toBe('true');

        jest.advanceTimersByTime(2000);
        await flushPromises();
        expect(wrapper.find('.check-row').attributes('data-running')).toBe('true');

        jest.advanceTimersByTime(2000);
        await flushPromises();
        expect(getChecks).toHaveBeenCalledTimes(3);
        expect(getChecks).toHaveBeenLastCalledWith(['AppUrlVerification']);

        // the new result passed, so the check moved to the closed "Passed" group
        await wrapper.findAll('.sw-settings-system-check-index__group-header button')[1].trigger('click');
        expect(wrapper.find('.check-row').attributes()).toEqual(
            expect.objectContaining({ 'data-status': 'OK', 'data-running': 'false' }),
        );
    });

    it('should run the checks without a current result when the page opens', async () => {
        const { run } = await createWrapper(
            jest.fn(() =>
                Promise.resolve([
                    check('ShopId', 'EXTERNAL', {}),
                    check('SalesChannelsReadiness', 'FEATURE', { checkedAt: '2026-11-24T08:00:00+00:00' }),
                    check('LocalesReadiness', 'FEATURE', null),
                ]),
            ),
        );

        expect(run).toHaveBeenCalledWith(['SalesChannelsReadiness', 'LocalesReadiness']);
    });

    it('should run all checks with one request', async () => {
        const { wrapper, run } = await createWrapper(
            jest.fn(() => Promise.resolve([check('AppUrlVerification', 'EXTERNAL', { status: 'ERROR', healthy: false })])),
        );

        await wrapper.find('.card-header .mt-button').trigger('click');
        await flushPromises();

        expect(run).toHaveBeenCalledTimes(1);
        expect(run).toHaveBeenCalledWith(null);
        expect(wrapper.find('.check-row').attributes('data-running')).toBe('true');
    });

    it('should only list the checks with the tag from the route', async () => {
        const { wrapper } = await createWrapper(
            jest.fn(() =>
                Promise.resolve([
                    check('AppUrlVerification', 'EXTERNAL', { status: 'ERROR', healthy: false }, ['apps']),
                    check('LocalesReadiness', 'FEATURE', { status: 'WARNING', healthy: false }),
                ]),
            ),
            jest.fn(() => Promise.resolve()),
            { tag: 'apps' },
        );

        expect(wrapper.findAll('.check-row').map((row) => row.attributes('data-name'))).toEqual(['AppUrlVerification']);
        expect(wrapper.findAll('.tag-filter option').map((option) => option.attributes('value'))).toEqual(['', 'apps']);
    });

    it('should put the chosen tag into the route', async () => {
        const { wrapper, replace } = await createWrapper(
            jest.fn(() => Promise.resolve([check('AppUrlVerification', 'EXTERNAL', {}, ['apps'])])),
        );

        await wrapper.find('.tag-filter').setValue('apps');

        expect(replace).toHaveBeenCalledWith({ query: { tag: 'apps' } });
    });
});
