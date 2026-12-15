/**
 * @sw-package framework
 */
import { createActionHost } from './action-host';
import { createOverrideOwner, runAsHostOwner } from './host-owner';
import type { Outcome } from './outcome';

type Request = { ids: string[] };
type Result = { deleted: string[] };

const plugin = createOverrideOwner('sw-product-list', 0);
const otherPlugin = createOverrideOwner('sw-product-list', 1);

function createHost(
    step: jest.Mock = jest.fn((request: Readonly<Request>) => Promise.resolve({ deleted: [...request.ids] })),
) {
    return { host: createActionHost<Request, Result, Outcome>('deletion:test', { step }), step };
}

describe('src/app/composables/hosts/action-host', () => {
    let createNotification: jest.SpyInstance;

    beforeEach(() => {
        createNotification = jest.spyOn(Shopware.Store.get('notification'), 'createNotification').mockReturnValue(null);
        jest.spyOn(console, 'error').mockImplementation(() => {});
        jest.spyOn(console, 'warn').mockImplementation(() => {});
    });

    afterEach(() => {
        jest.restoreAllMocks();
    });

    /**
     * @characterization
     */
    it('runs the hooks in the documented order', async () => {
        const calls: string[] = [];
        const { host } = createHost(
            jest.fn(() => {
                calls.push('step');
                return Promise.resolve({ deleted: [] });
            }),
        );

        host.onSuccess(() => {
            calls.push('onSuccess');
        });
        host.wrap(async (_request, { next }) => {
            calls.push('wrap');
            return next();
        });
        host.onBefore(() => {
            calls.push('onBefore');
        });
        host.modify((request) => {
            calls.push('modify');
            return request;
        });

        await host.run(
            { ids: ['a'] },
            {
                refresh: () => {
                    calls.push('refresh');
                },
            },
        );

        expect(calls).toEqual([
            'modify',
            'onBefore',
            'wrap',
            'step',
            'refresh',
            'onSuccess',
        ]);
    });

    /**
     * @characterization
     */
    it('chains the requests modify returns and passes the last one to onBefore and the step', async () => {
        const { host, step } = createHost();
        const seen: string[][] = [];

        host.modify((request) => ({ ...request, ids: request.ids.filter((id) => id !== 'blocked') }));
        host.modify((request) => {
            seen.push([...request.ids]);
            return { ...request, ids: [...request.ids, 'added'] };
        });
        host.onBefore((request) => {
            seen.push([...request.ids]);
        });

        const report = await host.run({ ids: ['a', 'blocked'] });

        expect(seen).toEqual([['a'], ['a', 'added']]);
        expect(step).toHaveBeenCalledWith({ ids: ['a', 'added'] }, expect.any(AbortSignal));
        expect(report).toMatchObject({ status: 'success', result: { deleted: ['a', 'added'] } });
    });

    /**
     * @characterization
     */
    it('drops the change of a modify that returns nothing and reports it', async () => {
        const { host, step } = createHost();

        runAsHostOwner(plugin, () => {
            host.modify(((request: Request) => {
                request.ids.filter((id) => id !== 'a');
            }) as never);
        });

        const report = await host.run({ ids: ['a'] });

        expect(step).toHaveBeenCalledWith({ ids: ['a'] }, expect.any(AbortSignal));
        expect(report.status).toBe('success');
        expect(console.error).toHaveBeenCalledWith(
            '[host deletion:test] "modify" of sw-product-list override #1 failed and is skipped for this run.',
            new Error('modify must return the request the run continues with, or `stop()`.'),
        );
    });

    /**
     * @characterization
     */
    it('hands modify a frozen request, so editing it in place fails loudly', async () => {
        const { host, step } = createHost();

        host.modify(((request: Request) => {
            request.ids.push('added');
            return request;
        }) as never);

        await host.run({ ids: ['a'] });

        expect(step).toHaveBeenCalledWith({ ids: ['a'] }, expect.any(AbortSignal));
        expect(console.error).toHaveBeenCalledWith(
            '[host deletion:test] "modify" of core failed and is skipped for this run.',
            expect.any(TypeError),
        );
    });

    /**
     * @characterization
     */
    it('hands onBefore a frozen request', async () => {
        const { host } = createHost();
        let isFrozen = false;

        host.onBefore((request) => {
            isFrozen = Object.isFrozen(request);
        });

        await host.run({ ids: ['a'] });

        expect(isFrozen).toBe(true);
    });

    /**
     * @characterization
     */
    it('takes a throwing plugin out of the run and keeps everything else going', async () => {
        const { host, step } = createHost();
        const laterHookOfSamePlugin = jest.fn();

        runAsHostOwner(plugin, () => {
            host.modify(() => {
                throw new Error('bug');
            });
            host.onSuccess(laterHookOfSamePlugin);
        });

        const report = await host.run({ ids: ['a'] });

        expect(step).toHaveBeenCalledWith({ ids: ['a'] }, expect.any(AbortSignal));
        expect(laterHookOfSamePlugin).not.toHaveBeenCalled();
        expect(report.status).toBe('success');
        expect(console.error).toHaveBeenCalledWith(
            '[host deletion:test] "modify" of sw-product-list override #1 failed and is skipped for this run.',
            expect.any(Error),
        );
    });

    /**
     * @characterization
     */
    it('stops on purpose from modify and shows only the stop outcome', async () => {
        const { host, step } = createHost();
        const onError = jest.fn();
        const refresh = jest.fn();

        host.onError(onError);
        host.modify((_request, { stop }) => stop({ errorMessage: 'Nothing left to delete.' }));

        const report = await host.run({ ids: ['a'] }, { refresh });

        expect(report).toMatchObject({ status: 'stopped', outcome: { errorMessage: 'Nothing left to delete.' } });
        expect(step).not.toHaveBeenCalled();
        expect(refresh).not.toHaveBeenCalled();
        expect(onError).not.toHaveBeenCalled();
        expect(createNotification).toHaveBeenCalledWith({
            variant: 'error',
            title: 'global.default.error',
            message: 'Nothing left to delete.',
        });
    });

    /**
     * @characterization
     */
    it('runs a hook registered for the run only on that run, with the closure it was created in', async () => {
        const { host } = createHost();
        let run = 0;

        host.modify((request, { onSuccess }) => {
            run += 1;
            const thisRun = run;

            if (thisRun === 1) {
                onSuccess(() => ({ messages: [{ variant: 'info', message: `run ${thisRun}` }] }));
            }

            return request;
        });

        const first = await host.run({ ids: ['a'] });
        const second = await host.run({ ids: ['b'] });

        expect(first.outcome.messages).toEqual([{ variant: 'info', message: 'run 1' }]);
        expect(second.outcome.messages).toEqual([]);
    });

    /**
     * @characterization
     */
    it('lets an onError errorMessage replace the default error', async () => {
        const { host } = createHost(jest.fn(() => Promise.reject(new Error('constraint'))));

        host.onError(({ error }) => ((error as Error).message === 'constraint' ? { errorMessage: 'Precise.' } : undefined));

        const report = await host.run({ ids: ['a'] }, { errorOutcome: () => ({ errorMessage: 'Generic.' }) });

        expect(report).toMatchObject({ status: 'error', outcome: { errorMessage: 'Precise.' } });
        expect(createNotification).toHaveBeenCalledTimes(1);
        expect(createNotification).toHaveBeenCalledWith(expect.objectContaining({ message: 'Precise.' }));
    });

    /**
     * @characterization
     */
    it('merges outcomes: messages add up, the last single field wins', async () => {
        const { host } = createHost();

        runAsHostOwner(plugin, () =>
            host.onSuccess(() => ({ successMessage: 'first', messages: [{ variant: 'info', message: 'a' }] })),
        );
        runAsHostOwner(otherPlugin, () =>
            host.onSuccess(() => ({ successMessage: 'second', messages: [{ variant: 'info', message: 'b' }] })),
        );

        const report = await host.run({ ids: ['a'] });

        expect(report.outcome).toEqual({
            successMessage: 'second',
            messages: [
                { variant: 'info', message: 'a' },
                { variant: 'info', message: 'b' },
            ],
        });
        expect(console.warn).toHaveBeenCalledWith(
            '[host deletion:test] Several plugins set "successMessage". The last one wins.',
        );
    });

    /**
     * @characterization
     */
    it('nests wraps with the first registered outermost and lets a wrap skip the step', async () => {
        const { host, step } = createHost();
        const calls: string[] = [];

        host.wrap(async (_request, { next }) => {
            calls.push('outer');
            return next();
        });
        host.wrap(() => {
            calls.push('inner');
            return Promise.resolve({ deleted: ['archived'] });
        });

        const report = await host.run({ ids: ['a'] });

        expect(calls).toEqual(['outer', 'inner']);
        expect(step).not.toHaveBeenCalled();
        expect(report).toMatchObject({ status: 'success', result: { deleted: ['archived'] } });
    });

    /**
     * @characterization
     */
    it('ends the run as stopped even if an outer wrap swallows an inner stop', async () => {
        const { host, step } = createHost();
        const fallback = jest.fn();

        host.wrap(async (_request, { next }) => {
            try {
                return await next();
            } catch {
                fallback();
                return { deleted: [] };
            }
        });
        host.wrap((_request, { stop }) => {
            stop({ errorMessage: 'Not today.' });
            return Promise.resolve({ deleted: [] });
        });

        const report = await host.run({ ids: ['a'] });

        expect(report.status).toBe('stopped');
        expect(step).not.toHaveBeenCalled();
        expect(fallback).toHaveBeenCalled();
    });

    /**
     * @characterization
     */
    it('rejects next() for an outer wrap once an inner wrap stopped, so after-work is skipped', async () => {
        const { host } = createHost();
        const afterWork = jest.fn();

        host.wrap(async (_request, { next }) => {
            const result = await next();
            afterWork();
            return result;
        });
        host.wrap((_request, { stop }) => Promise.resolve(stop()));

        const report = await host.run({ ids: ['a'] });

        expect(report.status).toBe('stopped');
        expect(afterWork).not.toHaveBeenCalled();
    });

    /**
     * @characterization
     */
    it('ignores stop() after next() because the step already ran', async () => {
        const { host, step } = createHost();

        host.wrap(async (_request, { next, stop }) => {
            const result = await next();
            stop({ errorMessage: 'too late' });
            return result;
        });

        const report = await host.run({ ids: ['a'] });

        expect(step).toHaveBeenCalled();
        expect(report.status).toBe('success');
    });

    /**
     * @characterization
     */
    it('aborts the signal on stop', async () => {
        const { host } = createHost();
        let signal: AbortSignal | undefined;

        host.modify((_request, context) => {
            signal = context.signal;
            return context.stop();
        });

        await host.run({ ids: ['a'] });

        expect(signal?.aborted).toBe(true);
    });

    /**
     * @characterization
     */
    it('removes a hook with the function its registration returns', async () => {
        const { host } = createHost();
        const hook = jest.fn();
        const remove = host.onBefore(hook);

        remove();
        await host.run({ ids: ['a'] });

        expect(hook).not.toHaveBeenCalled();
    });
});
