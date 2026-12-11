import { describe, it, mock } from 'node:test';
import assert from 'node:assert/strict';

import {
    JOBS_PER_PAGE,
    buildMessage,
    fetchRunJobs,
    postToSlack,
    reportAcceptanceStatus,
    runJobsUrl,
    selectAcceptanceJobs,
    type WorkflowJob,
} from './acceptance-slack-status.ts';
import { HttpError } from './push-coverage-to-getdx.ts';

const API_URL = 'https://api.github.com';
const REPO = 'shopware/shopware';
const RUN_ID = '123';
const WEBHOOK_URL = 'https://hooks.slack.test/workflow';

const response = (body: unknown, status = 200) => ({
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
    text: async () => JSON.stringify(body),
});

const job = (id: number, name: string, conclusion: string | null = 'success'): WorkflowJob => ({ id, name, conclusion });

const jobsPage = (count: number, firstId: number): WorkflowJob[] =>
    Array.from({ length: count }, (_, index) => job(firstId + index, `phpunit (${firstId + index})`));

const noSleep = async () => {};

describe('runJobsUrl', () => {
    it('asks for 50 jobs per page', () => {
        assert.equal(JOBS_PER_PAGE, 50);
        assert.equal(
            runJobsUrl(API_URL, REPO, RUN_ID, 2),
            'https://api.github.com/repos/shopware/shopware/actions/runs/123/jobs?per_page=50&page=2',
        );
    });
});

describe('fetchRunJobs', () => {
    it('reads page after page until a page is not full and sends the token', async () => {
        const fetchMock = mock.fn(async (url: string) => {
            const page = Number(new URL(url).searchParams.get('page'));

            return response({ jobs: page < 3 ? jobsPage(JOBS_PER_PAGE, page * 100) : jobsPage(7, 300) });
        });

        const jobs = await fetchRunJobs(API_URL, REPO, RUN_ID, 'secret', noSleep, fetchMock as unknown as typeof fetch);

        assert.equal(jobs.length, 2 * JOBS_PER_PAGE + 7);
        assert.deepEqual(
            fetchMock.mock.calls.map((call) => call.arguments[0]),
            [1, 2, 3].map((page) => runJobsUrl(API_URL, REPO, RUN_ID, page)),
        );
        const init = (fetchMock.mock.calls[0].arguments as unknown as [string, RequestInit])[1];
        assert.equal((init.headers as Record<string, string>).Authorization, 'Bearer secret');
    });

    it('asks for one more page when a page is exactly full', async () => {
        const fetchMock = mock.fn(async (url: string) =>
            response({ jobs: new URL(url).searchParams.get('page') === '1' ? jobsPage(JOBS_PER_PAGE, 100) : [] }),
        );

        const jobs = await fetchRunJobs(API_URL, REPO, RUN_ID, 'secret', noSleep, fetchMock as unknown as typeof fetch);

        assert.equal(jobs.length, JOBS_PER_PAGE);
        assert.equal(fetchMock.mock.callCount(), 2);
    });

    it('retries a server error and waits in between', async () => {
        let attempt = 0;
        const fetchMock = mock.fn(async () => (++attempt === 1 ? response('bad gateway', 502) : response({ jobs: [] })));
        const sleep = mock.fn(noSleep);
        const warn = mock.method(console, 'warn', () => {});

        try {
            assert.deepEqual(
                await fetchRunJobs(API_URL, REPO, RUN_ID, 'secret', sleep, fetchMock as unknown as typeof fetch),
                [],
            );
        } finally {
            warn.mock.restore();
        }

        assert.equal(fetchMock.mock.callCount(), 2);
        assert.equal(sleep.mock.callCount(), 1);
    });

    it('does not retry a client error', async () => {
        const fetchMock = mock.fn(async () => response('not found', 404));
        const sleep = mock.fn(noSleep);

        await assert.rejects(
            fetchRunJobs(API_URL, REPO, RUN_ID, 'secret', sleep, fetchMock as unknown as typeof fetch),
            (error: Error) => error.cause instanceof HttpError && error.cause.status === 404,
        );
        assert.equal(fetchMock.mock.callCount(), 1);
        assert.equal(sleep.mock.callCount(), 0);
    });

    it('fails when the answer has no job list', async () => {
        const fetchMock = mock.fn(async () => response({ message: 'unexpected' }));

        await assert.rejects(
            fetchRunJobs(API_URL, REPO, RUN_ID, 'secret', noSleep, fetchMock as unknown as typeof fetch),
            (error: Error) => /no job list/.test(String((error.cause as Error).message)),
        );
    });
});

describe('selectAcceptanceJobs', () => {
    it('keeps only acceptance jobs', () => {
        const jobs = [
            job(1, 'integration / phpunit (8.4, mysql)'),
            job(2, 'acceptance / acceptance (Platform, 8.4, 1, 3, true)'),
            job(3, 'acceptance / acceptance-status-check'),
        ];

        assert.deepEqual(
            selectAcceptanceJobs(jobs).map((selected) => selected.id),
            [2],
        );
    });

    it('sorts non-major before major, then by PHP version and shard, with Install and currents=false last', () => {
        const names = [
            'acceptance / acceptance (Install, 8.4, 1, 1, true)',
            'acceptance / acceptance (Platform, major, 8.2, 1, 3, true)',
            'acceptance / acceptance (Platform, 8.4, 10, 12, true)',
            'acceptance / acceptance (Platform, 8.4, 2, 12, false)',
            'acceptance / acceptance (Platform, 8.4, 2, 12, true)',
            'acceptance / acceptance (Platform, 8.2, 3, 12, true)',
        ];

        assert.deepEqual(
            selectAcceptanceJobs(names.map((name, index) => job(index, name))).map((selected) => selected.name),
            [
                'acceptance / acceptance (Platform, 8.2, 3, 12, true)',
                'acceptance / acceptance (Platform, 8.4, 2, 12, true)',
                'acceptance / acceptance (Platform, 8.4, 2, 12, false)',
                'acceptance / acceptance (Platform, 8.4, 10, 12, true)',
                'acceptance / acceptance (Platform, major, 8.2, 1, 3, true)',
                'acceptance / acceptance (Install, 8.4, 1, 1, true)',
            ],
        );
    });

    it('keeps an acceptance job with an unknown name shape and puts it last', () => {
        const jobs = [
            job(1, 'acceptance / acceptance (something new)'),
            job(2, 'acceptance / acceptance (Platform, 8.4, 1, 3, true)'),
        ];

        assert.deepEqual(
            selectAcceptanceJobs(jobs).map((selected) => selected.id),
            [2, 1],
        );
    });
});

describe('buildMessage', () => {
    it('marks every conclusion and links the jobs that need a look', () => {
        const message = buildMessage(
            [
                job(1, 'passed', 'success'),
                job(2, 'failed', 'failure'),
                job(3, 'cancelled', 'cancelled'),
                job(4, 'skipped', 'skipped'),
                job(5, 'running', null),
            ],
            REPO,
            RUN_ID,
        );

        assert.equal(
            message,
            [
                '✅ passed',
                '❌ failed ( https://github.com/shopware/shopware/actions/runs/123/job/2 )',
                '❌ cancelled ( https://github.com/shopware/shopware/actions/runs/123/job/3 )',
                '⏭️ skipped',
                '❓ running ( https://github.com/shopware/shopware/actions/runs/123/job/5 )',
            ].join('\n'),
        );
    });

    it('starts with the run label when there is one', () => {
        assert.equal(buildMessage([job(1, 'passed')], REPO, RUN_ID, 'Major'), '*Major*\n✅ passed');
    });
});

describe('postToSlack', () => {
    it('posts the message as JSON', async () => {
        const fetchMock = mock.fn(async () => response('ok'));

        await postToSlack(WEBHOOK_URL, 'hello', fetchMock as unknown as typeof fetch);

        const [url, init] = fetchMock.mock.calls[0].arguments as unknown as [string, RequestInit];
        assert.equal(url, WEBHOOK_URL);
        assert.equal(init.method, 'POST');
        assert.deepEqual(JSON.parse(String(init.body)), { message: 'hello' });
    });

    it('fails when Slack rejects the message', async () => {
        const fetchMock = mock.fn(async () => response('invalid_payload', 400));

        await assert.rejects(
            postToSlack(WEBHOOK_URL, 'hello', fetchMock as unknown as typeof fetch),
            (error: unknown) => error instanceof HttpError && error.status === 400,
        );
    });
});

describe('reportAcceptanceStatus', () => {
    const options = {
        apiUrl: API_URL,
        repo: REPO,
        runId: RUN_ID,
        token: 'secret',
        webhookUrl: WEBHOOK_URL,
        runLabel: 'Major',
    };

    const fetchFor = (jobs: WorkflowJob[], slackStatus = 200) =>
        mock.fn(async (url: string) => (url === WEBHOOK_URL ? response('ok', slackStatus) : response({ jobs })));

    it('reports a failed shard of the major run and leaves other jobs out', async () => {
        const fetchMock = fetchFor([
            job(456, 'acceptance / acceptance (Platform, major, 8.2, 1, 3, true)', 'failure'),
            job(457, 'acceptance / acceptance (Platform, major, 8.2, 2, 3, true)', 'success'),
            job(458, 'integration-major / phpunit-major', 'failure'),
        ]);

        const message = await reportAcceptanceStatus(options, noSleep, fetchMock as unknown as typeof fetch);

        assert.equal(
            message,
            [
                '*Major*',
                '❌ acceptance / acceptance (Platform, major, 8.2, 1, 3, true) ( https://github.com/shopware/shopware/actions/runs/123/job/456 )',
                '✅ acceptance / acceptance (Platform, major, 8.2, 2, 3, true)',
            ].join('\n'),
        );
        const slackCall = fetchMock.mock.calls.find((call) => call.arguments[0] === WEBHOOK_URL);
        assert.ok(slackCall);
        const init = (slackCall.arguments as unknown as [string, RequestInit])[1];
        assert.deepEqual(JSON.parse(String(init.body)), { message });
    });

    it('fails when Slack rejects the message', async () => {
        const fetchMock = fetchFor([job(1, 'acceptance / acceptance (Platform, 8.4, 1, 3, true)')], 400);

        await assert.rejects(
            reportAcceptanceStatus(options, noSleep, fetchMock as unknown as typeof fetch),
            (error: Error) => error.cause instanceof HttpError && error.cause.status === 400,
        );
    });

    const slackCalls = (fetchMock: { mock: { calls: { arguments: unknown[] }[] } }) =>
        fetchMock.mock.calls.filter((call) => call.arguments[0] === WEBHOOK_URL).length;

    it('posts again when Slack answers 429', async () => {
        let slackAttempt = 0;
        const fetchMock = mock.fn(async (url: string) => {
            if (url !== WEBHOOK_URL) {
                return response({ jobs: [job(1, 'acceptance / acceptance (Platform, 8.4, 1, 3, true)')] });
            }

            return ++slackAttempt === 1 ? response('rate limited', 429) : response('ok');
        });
        const sleep = mock.fn(noSleep);
        const warn = mock.method(console, 'warn', () => {});

        try {
            await reportAcceptanceStatus(options, sleep, fetchMock as unknown as typeof fetch);
        } finally {
            warn.mock.restore();
        }

        assert.equal(slackCalls(fetchMock), 2);
        assert.equal(sleep.mock.callCount(), 1);
    });

    for (const [name, slackAnswer] of [
        ['a server error', async () => response('bad gateway', 502)],
        [
            'a timeout',
            async () => {
                throw new DOMException('The operation was aborted due to timeout', 'TimeoutError');
            },
        ],
    ] as const) {
        it(`does not post a second time after ${name}, Slack may have taken the message`, async () => {
            const fetchMock = mock.fn(async (url: string) =>
                url === WEBHOOK_URL
                    ? slackAnswer()
                    : response({ jobs: [job(1, 'acceptance / acceptance (Platform, 8.4, 1, 3, true)')] }),
            );
            const sleep = mock.fn(noSleep);

            await assert.rejects(
                reportAcceptanceStatus(options, sleep, fetchMock as unknown as typeof fetch),
                /Slack webhook request failed after 1 attempt/,
            );
            assert.equal(slackCalls(fetchMock), 1);
            assert.equal(sleep.mock.callCount(), 0);
        });
    }

    it('fails without posting when the run has no acceptance job', async () => {
        const fetchMock = fetchFor([job(1, 'integration / phpunit (8.4, mysql)')]);

        await assert.rejects(
            reportAcceptanceStatus(options, noSleep, fetchMock as unknown as typeof fetch),
            /has no acceptance job among its 1 job\(s\)/,
        );
        assert.equal(
            fetchMock.mock.calls.some((call) => call.arguments[0] === WEBHOOK_URL),
            false,
        );
    });
});
