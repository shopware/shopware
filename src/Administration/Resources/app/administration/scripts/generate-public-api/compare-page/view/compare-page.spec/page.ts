/**
 * @sw-package framework
 *
 * Mounts the compare page against the fixture GitHub and a stand-in for the Worker, for the specs here.
 */
import { DeviceHelperPlugin } from '@shopware-ag/meteor-component-library';
import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { createI18n } from 'vue-i18n';
import { compareCommitTrees } from '../../../break-check/comparison';
import { reportOf } from '../../../break-check/report';
import type { Report } from '../../../break-check/report';
import { readSourceTree } from '../../../source/source-tree';
import type { BrowserCaches } from '../../browser-caches';
import type { HttpResponse } from '../../http';
import {
    BASE_COMMIT,
    HEAD_COMMIT,
    REPOSITORY,
    featureRegistryOf,
    fixtureCase,
    fixtureGitHub,
} from '../../testing/fixture-github';
import { respond } from '../../testing/http-response';
import ComparePage from '../compare-page.vue';

/** @private */
export const API = `https://api.github.com/repos/${REPOSITORY}`;

/** @private */
export const RAW = 'https://raw.githubusercontent.com/';

/** @private */
export const RUN_URL = `https://github.com/${REPOSITORY}/actions/runs/123`;

/** @private */
export const OLDER_HEAD = 'd'.repeat(40);

/** @private */
export const CHECKER = 'c'.repeat(40);

/** @private */
export const REPORT_PATH = `reports/${BASE_COMMIT}..${HEAD_COMMIT}`;

const blockMoved = fixtureCase('block-moved');

/** @private */
export const STORED_AT = new Date('2026-12-01T10:00:00Z');

/** @private */
export function minutesAfterStoring(minutes: number): Date {
    return new Date(STORED_AT.getTime() + minutes * 60_000);
}

/**
 * @private
 *
 * The report the pipeline writes for the fixture, with a finding whose text holds markup.
 */
export const STORED_REPORT: Report = (() => {
    const report = reportOf(
        compareCommitTrees(
            { base: BASE_COMMIT, head: HEAD_COMMIT },
            { baseTree: readSourceTree(blockMoved.beforeRoot), headTree: readSourceTree(blockMoved.afterRoot) },
            featureRegistryOf(blockMoved.majorFlags),
        ),
        CHECKER,
        STORED_AT,
    );
    const [first, ...others] = report.findings;

    return {
        ...report,
        findings: [{ ...first, explanation: `<img src=x onerror=alert(1)> ${first.explanation}` }, ...others],
    };
})();

/** @private */
export function stored(body: unknown, status = 200): HttpResponse {
    return respond(body, status, { 'content-type': 'application/json; charset=utf-8' });
}

/** @private */
export function pointer(state: 'building' | 'ready' | 'failed', head = HEAD_COMMIT): HttpResponse {
    return stored({ state, base: BASE_COMMIT, head, runUrl: RUN_URL, updatedAt: STORED_AT.toISOString() });
}

interface OpenOptions {
    /** Answers an address before the fixture does. */
    overrides?: (url: string) => HttpResponse | undefined;
    /** These addresses get their answer only once the test calls `releaseHeldBack`. */
    holdBack?: (url: string) => boolean;
    /** What the Worker answers, by the address below `api/`. Without it, the page has no Worker. */
    store?: Record<string, HttpResponse>;
    /** The Cache Storage of the browser. Without it, the page keeps nothing between visits. */
    caches?: BrowserCaches;
    /** Without it, it is a few minutes after the fixture pointers and reports were stored. */
    now?: Date;
}

/** @private */
export function open(
    search: string,
    { overrides, holdBack = () => false, store, caches, now = minutesAfterStoring(5) }: OpenOptions = {},
) {
    // Like the Worker: a pull request without a pointer has none, and a missing report is a 404.
    const fromStore = (address: string): HttpResponse =>
        store?.[address] ?? (address.startsWith('pulls/') ? stored({ state: 'none' }) : stored({}, 404));
    const github = fixtureGitHub(
        blockMoved,
        (url) => overrides?.(url) ?? (store && url.startsWith('api/') ? fromStore(url.slice(4)) : undefined),
    );
    const addresses: string[] = [];
    const authorizations: Array<string | undefined> = [];
    const scheduled: Array<{ callback: () => void; delay: number }> = [];
    let releaseHeldBack = (): void => {};
    const heldBack = new Promise<void>((resolve) => {
        releaseHeldBack = resolve;
    });

    const wrapper: VueWrapper = mount(ComparePage, {
        attachTo: document.body,
        props: {
            environment: {
                location: { search },
                history: { replaceState: (_state: unknown, _unused: string, url: string) => addresses.push(url) },
                later: (callback: () => void, delay: number) => scheduled.push({ callback, delay }),
                now: () => now,
                checker: CHECKER,
                caches,
                fetch: async (url: string, init?: { headers: Record<string, string> }) => {
                    authorizations.push(init?.headers.Authorization);

                    if (holdBack(url)) {
                        await heldBack;
                    }

                    return github.fetch(url, init);
                },
            },
        },
        global: {
            plugins: [
                createI18n({ legacy: false, locale: 'en', fallbackLocale: 'en' }),
                DeviceHelperPlugin,
            ],
        },
    });

    const text = (selector: string): string => wrapper.find(selector).text().replace(/\s+/g, ' ').trim();

    return {
        wrapper,
        requests: github.requests,
        raw: () => github.requests.filter((url) => url.startsWith(RAW)),
        addresses,
        authorizations,
        scheduled,
        releaseHeldBack,
        notice: () => (wrapper.find('.page__notice').exists() ? text('.page__notice') : ''),
        summary: () => text('.summary__title'),
        origin: () => text('.summary__small'),
        note: () => text('.page__note'),
        hasReport: () => wrapper.find('.split').exists(),
        hasCompareHere: () => wrapper.findAll('button').some((button) => button.text() === 'Compare here'),
        async compareHere() {
            const button = wrapper.findAll('button').find((one) => one.text() === 'Compare here');

            if (button === undefined) {
                throw new Error('The page offers no Compare here.');
            }

            await button.trigger('click');
        },
        async type(value: string) {
            await wrapper.find('.page__compare input[type="text"]').setValue(value);
            await wrapper.find('form').trigger('submit');
        },
        async finished() {
            await flushPromises();

            for (let turn = 0; turn < 500 && wrapper.find('.mt-progress-bar').exists(); turn += 1) {
                await new Promise((resolve) => {
                    setTimeout(resolve, 1);
                });
            }

            await flushPromises();
        },
    };
}
