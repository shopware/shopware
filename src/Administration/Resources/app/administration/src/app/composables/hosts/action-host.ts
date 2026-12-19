/**
 * @sw-package framework
 *
 * @experimental stableVersion:v6.9.0 feature:ADMIN_COMPOSITION_API_EXTENSION_SYSTEM
 */
import type { HostOwner } from './host-owner';
import { getCurrentHostOwner, reportHookError } from './host-owner';
import type { Outcome } from './outcome';
import { mergeOutcomes, showOutcome } from './outcome';

type Awaitable<T> = T | Promise<T>;

declare const stoppedBrand: unique symbol;

/**
 * What `stop()` returns, so a hook can end with `return stop(outcome)` where it would otherwise
 * return the changed request.
 *
 * @private
 */
export type Stopped = { readonly [stoppedBrand]: true };

const STOPPED = Object.freeze({}) as Stopped;

/**
 * Passed to every hook that runs before the step. `onSuccess` and `onError` registered here apply to
 * the current run only, which is how a hook carries a value it computed to the end of the run.
 *
 * @private
 */
export type RunContext<TRequest, TResult, TOutcome extends Outcome> = {
    /** Ends the run on purpose: no step, no `onSuccess`/`onError`; only `outcome` is shown. */
    stop: (outcome?: TOutcome) => Stopped;
    /** Aborted by `stop()`. Pass it to your own requests so they are cancelled with the run. */
    signal: AbortSignal;
    onSuccess: (hook: SuccessHook<TRequest, TResult, TOutcome>) => void;
    onError: (hook: ErrorHook<TRequest, TOutcome>) => void;
};

/**
 * The context of a `wrap` hook: a {@link RunContext} plus `next`.
 *
 * @private
 */
export type WrapContext<TRequest, TResult, TOutcome extends Outcome> = RunContext<TRequest, TResult, TOutcome> & {
    /** Runs the inner wraps and core's step. Rejects if an inner wrap stops the run. */
    next: () => Promise<TResult>;
};

/**
 * Receives the request frozen and returns the request the run continues with:
 * `({ ...request, ids: kept })`. Returning nothing is a bug and drops the hook's change.
 *
 * @private
 */
export type ModifyHook<TRequest, TResult, TOutcome extends Outcome> = (
    request: Readonly<TRequest>,
    context: RunContext<TRequest, TResult, TOutcome>,
) => Awaitable<TRequest | Stopped>;

/** @private */
export type BeforeHook<TRequest, TResult, TOutcome extends Outcome> = (
    request: Readonly<TRequest>,
    context: RunContext<TRequest, TResult, TOutcome>,
) => Awaitable<void | Stopped>;

/** @private */
export type WrapHook<TRequest, TResult, TOutcome extends Outcome> = (
    request: Readonly<TRequest>,
    context: WrapContext<TRequest, TResult, TOutcome>,
) => Promise<TResult | Stopped>;

/** @private */
export type SuccessHook<TRequest, TResult, TOutcome extends Outcome> = (run: {
    request: Readonly<TRequest>;
    result: TResult;
}) => Awaitable<TOutcome | void>;

/** @private */
export type ErrorHook<TRequest, TOutcome extends Outcome> = (run: {
    request: Readonly<TRequest>;
    error: unknown;
}) => Awaitable<TOutcome | void>;

/**
 * What core contributes to a run. A host can be created with parts of it, and every `run()` can add
 * or replace parts - Options API components build their step from `this`, which a host created in
 * `setup()` cannot reach.
 *
 * @private
 */
export type ActionDefinition<TRequest, TResult, TOutcome extends Outcome> = {
    /** The work itself, including what "nothing to do" means. */
    step: (request: Readonly<TRequest>, signal: AbortSignal) => Promise<TResult>;
    /** Brings the UI up to date after a successful step. Runs before `onSuccess`. */
    refresh?: (result: TResult) => Awaitable<unknown>;
    /** Core's default outcome on success. */
    successOutcome?: (result: TResult) => TOutcome | void;
    /** Core's default outcome on error. */
    errorOutcome?: (error: unknown) => TOutcome | void;
};

/**
 * The report a run resolves with. Runs never reject: failures and stops are statuses.
 *
 * @private
 */
export type RunReport<TRequest, TResult, TOutcome extends Outcome> =
    | { status: 'success'; request: Readonly<TRequest>; result: TResult; outcome: TOutcome }
    | { status: 'error'; request: Readonly<TRequest>; error: unknown; outcome: TOutcome }
    | { status: 'stopped'; request: Readonly<TRequest>; outcome: TOutcome };

/**
 * A host around something core does. Plugins use the five hooks; core calls `run()`.
 *
 * @private
 */
export type ActionHost<TRequest extends object, TResult, TOutcome extends Outcome> = {
    /** Changes what the run does by returning a new request. The only hook that may change anything. */
    modify: (hook: ModifyHook<TRequest, TResult, TOutcome>) => () => void;
    /** Checks the final request just before core acts. Read-only; may `stop()`. */
    onBefore: (hook: BeforeHook<TRequest, TResult, TOutcome>) => () => void;
    /** Changes how core does the step. The first registered wrap is the outermost. */
    wrap: (hook: WrapHook<TRequest, TResult, TOutcome>) => () => void;
    /** Reacts after the step succeeded and the UI was refreshed. Returns what the user should see. */
    onSuccess: (hook: SuccessHook<TRequest, TResult, TOutcome>) => () => void;
    /** Reacts after the step failed. An `errorMessage` replaces core's message. */
    onError: (hook: ErrorHook<TRequest, TOutcome>) => () => void;
    /** Runs the action. Core only. */
    run: (
        request: TRequest,
        definition?: Partial<ActionDefinition<TRequest, TResult, TOutcome>>,
    ) => Promise<RunReport<TRequest, TResult, TOutcome>>;
};

type Entry<THook> = { hook: THook; owner: HostOwner };

/**
 * Thrown into `next()` and used as the abort reason when a run is stopped.
 *
 * @private
 */
class RunStoppedError extends Error {
    constructor(public readonly outcome: Outcome | undefined) {
        super('The run was stopped.');
        this.name = 'RunStoppedError';
    }
}

/**
 * A shallow, frozen copy of `request`, with its arrays copied and frozen too. Writing to it throws,
 * so a hook that edits the request instead of returning a new one fails loudly. Entities inside stay
 * mutable: the repository tracks their changes on the object itself.
 */
function freezeRequest<TRequest extends object>(request: TRequest): Readonly<TRequest> {
    const copy = { ...request } as Record<string, unknown>;

    Object.keys(copy).forEach((key) => {
        if (Array.isArray(copy[key])) {
            copy[key] = Object.freeze([...(copy[key] as unknown[])]);
        }
    });

    return Object.freeze(copy) as Readonly<TRequest>;
}

function isRequest(value: unknown): value is object {
    return typeof value === 'object' && value !== null && !Array.isArray(value) && value !== STOPPED;
}

function throwIfStopped(signal: AbortSignal): void {
    if (signal.aborted) {
        throw signal.reason as RunStoppedError;
    }
}

type Hooks<TRequest, TResult, TOutcome extends Outcome> = {
    modify: Entry<ModifyHook<TRequest, TResult, TOutcome>>[];
    onBefore: Entry<BeforeHook<TRequest, TResult, TOutcome>>[];
    wrap: Entry<WrapHook<TRequest, TResult, TOutcome>>[];
    onSuccess: Entry<SuccessHook<TRequest, TResult, TOutcome>>[];
    onError: Entry<ErrorHook<TRequest, TOutcome>>[];
};

/**
 * One run of an action. Holds what only this run knows: the request so far, the owners taken out
 * after a throw, the hooks registered for this run, and whether it was stopped.
 */
class ActionRun<TRequest extends object, TResult, TOutcome extends Outcome> {
    private readonly controller = new AbortController();

    private readonly skippedOwners = new Set<HostOwner>();

    private readonly runHooks: Pick<Hooks<TRequest, TResult, TOutcome>, 'onSuccess' | 'onError'> = {
        onSuccess: [],
        onError: [],
    };

    private stopped = false;

    private stopOutcome: TOutcome | undefined;

    private request: Readonly<TRequest>;

    constructor(
        private readonly hostId: string,
        private readonly hooks: Hooks<TRequest, TResult, TOutcome>,
        private readonly definition: ActionDefinition<TRequest, TResult, TOutcome>,
        request: TRequest,
    ) {
        this.request = freezeRequest(request);
    }

    async execute(): Promise<RunReport<TRequest, TResult, TOutcome>> {
        await this.runModify();

        if (this.stopped) {
            return this.finishStopped();
        }

        await this.runOnBefore();

        if (this.stopped) {
            return this.finishStopped();
        }

        let result: TResult;

        try {
            result = await this.createChain()();
        } catch (error) {
            return this.stopped ? this.finishStopped() : this.finishFailed(error);
        }

        // A wrap may swallow an inner stop; the run still ends as stopped.
        return this.stopped ? this.finishStopped() : this.finishSucceeded(result);
    }

    private createContext(owner: HostOwner): RunContext<TRequest, TResult, TOutcome> {
        return {
            stop: (outcome) => {
                if (!this.stopped) {
                    this.stopped = true;
                    this.stopOutcome = outcome;
                    this.controller.abort(new RunStoppedError(outcome));
                }

                return STOPPED;
            },
            signal: this.controller.signal,
            onSuccess: (hook) => this.runHooks.onSuccess.push({ hook, owner }),
            onError: (hook) => this.runHooks.onError.push({ hook, owner }),
        };
    }

    private skip(hook: string, owner: HostOwner, error: unknown): void {
        reportHookError(this.hostId, hook, owner, error);
        this.skippedOwners.add(owner);
    }

    /** Calls `callback` for each hook whose owner is still active, one after another, until a stop. */
    private async forEachActive<THook>(
        entries: Entry<THook>[],
        callback: (entry: Entry<THook>) => Promise<void>,
    ): Promise<void> {
        for (const entry of [...entries]) {
            if (this.stopped) {
                return;
            }

            if (!this.skippedOwners.has(entry.owner)) {
                await callback(entry);
            }
        }
    }

    private runModify(): Promise<void> {
        return this.forEachActive(this.hooks.modify, async ({ hook, owner }) => {
            try {
                const returned = await hook(this.request, this.createContext(owner));

                if (this.stopped) {
                    return;
                }

                if (!isRequest(returned)) {
                    throw new Error('modify must return the request the run continues with, or `stop()`.');
                }

                this.request = freezeRequest(returned as TRequest);
            } catch (error) {
                // The request stays as the previous hook returned it.
                this.skip('modify', owner, error);
            }
        });
    }

    private runOnBefore(): Promise<void> {
        return this.forEachActive(this.hooks.onBefore, async ({ hook, owner }) => {
            try {
                await hook(this.request, this.createContext(owner));
            } catch (error) {
                this.skip('onBefore', owner, error);
            }
        });
    }

    /** Nests the wraps around the step, the first registered outermost. */
    private createChain(): () => Promise<TResult> {
        const step = () => this.definition.step(this.request, this.controller.signal);

        return [...this.hooks.wrap].reduceRight<() => Promise<TResult>>(
            (next, { hook, owner }) =>
                () =>
                    this.skippedOwners.has(owner) ? next() : this.callWrap(hook, owner, next),
            step,
        );
    }

    private async callWrap(
        hook: WrapHook<TRequest, TResult, TOutcome>,
        owner: HostOwner,
        next: () => Promise<TResult>,
    ): Promise<TResult> {
        const context = this.createContext(owner);
        const { signal } = this.controller;
        let nextCalled = false;

        const returned = await hook(this.request, {
            ...context,
            stop: (outcome) => {
                if (nextCalled) {
                    console.error(
                        `[host ${this.hostId}] stop() after next() in a wrap of ${owner.name} is ignored: the step already ran.`,
                    );
                    return STOPPED;
                }

                return context.stop(outcome);
            },
            next: async () => {
                if (nextCalled) {
                    throw new Error(`[host ${this.hostId}] next() was called twice in a wrap of ${owner.name}.`);
                }

                nextCalled = true;
                throwIfStopped(signal);

                const result = await next();

                // An inner wrap may stop and return normally; this wrap still has to see the stop, or its
                // after-work would run for a step that never happened.
                throwIfStopped(signal);

                return result;
            },
        });

        if (returned !== STOPPED) {
            return returned as TResult;
        }

        if (signal.aborted) {
            throw signal.reason as RunStoppedError;
        }

        throw new Error(`[host ${this.hostId}] a wrap of ${owner.name} returned stop() after next(): the step already ran.`);
    }

    private async collectOutcomes<TArgument>(
        hookName: string,
        entries: Entry<(argument: TArgument) => Awaitable<TOutcome | void>>[],
        argument: TArgument,
    ): Promise<TOutcome[]> {
        const outcomes: TOutcome[] = [];

        await this.forEachActive(entries, async ({ hook, owner }) => {
            try {
                const outcome = await hook(argument);

                if (outcome) {
                    outcomes.push(outcome);
                }
            } catch (error) {
                this.skip(hookName, owner, error);
            }
        });

        return outcomes;
    }

    private async finishSucceeded(result: TResult): Promise<RunReport<TRequest, TResult, TOutcome>> {
        try {
            await this.definition.refresh?.(result);
        } catch (error) {
            console.error(`[host ${this.hostId}] refresh failed.`, error);
        }

        const pluginOutcomes = await this.collectOutcomes(
            'onSuccess',
            [
                ...this.hooks.onSuccess,
                ...this.runHooks.onSuccess,
            ],
            { request: this.request, result },
        );
        const outcome = mergeOutcomes<TOutcome>(this.hostId, this.definition.successOutcome?.(result), pluginOutcomes);
        showOutcome(outcome, 'success');

        return { status: 'success', request: this.request, result, outcome };
    }

    private async finishFailed(error: unknown): Promise<RunReport<TRequest, TResult, TOutcome>> {
        const pluginOutcomes = await this.collectOutcomes(
            'onError',
            [
                ...this.hooks.onError,
                ...this.runHooks.onError,
            ],
            { request: this.request, error },
        );
        const outcome = mergeOutcomes<TOutcome>(this.hostId, this.definition.errorOutcome?.(error), pluginOutcomes);
        showOutcome(outcome, 'error');

        return { status: 'error', request: this.request, error, outcome };
    }

    private finishStopped(): RunReport<TRequest, TResult, TOutcome> {
        const outcome = (this.stopOutcome ?? {}) as TOutcome;
        showOutcome(outcome, 'stopped');

        return { status: 'stopped', request: this.request, outcome };
    }
}

/**
 * Creates the hook registry and the run pipeline every action host shares:
 *
 * ```text
 * modify → onBefore → wrap → step → refresh → onSuccess | onError → messages
 * ```
 *
 * @private
 */
export function createActionHost<TRequest extends object, TResult, TOutcome extends Outcome = Outcome>(
    hostId: string,
    baseDefinition: Partial<ActionDefinition<TRequest, TResult, TOutcome>> = {},
): ActionHost<TRequest, TResult, TOutcome> {
    const hooks: Hooks<TRequest, TResult, TOutcome> = {
        modify: [],
        onBefore: [],
        wrap: [],
        onSuccess: [],
        onError: [],
    };

    function register<THook>(list: Entry<THook>[], hook: THook): () => void {
        const entry = { hook, owner: getCurrentHostOwner() };
        list.push(entry);

        return () => {
            const index = list.indexOf(entry);

            if (index !== -1) {
                list.splice(index, 1);
            }
        };
    }

    return {
        modify: (hook) => register(hooks.modify, hook),
        onBefore: (hook) => register(hooks.onBefore, hook),
        wrap: (hook) => register(hooks.wrap, hook),
        onSuccess: (hook) => register(hooks.onSuccess, hook),
        onError: (hook) => register(hooks.onError, hook),
        run(request, runDefinition = {}) {
            const definition = { ...baseDefinition, ...runDefinition };

            if (!definition.step) {
                throw new Error(`[host ${hostId}] run() needs a step.`);
            }

            return new ActionRun(
                hostId,
                hooks,
                definition as ActionDefinition<TRequest, TResult, TOutcome>,
                request,
            ).execute();
        },
    };
}
