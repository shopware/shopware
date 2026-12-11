/**
 * @sw-package framework
 *
 * Child processes for the check: running a tool without throwing, printing the
 * command that reproduces a run, and bounding how many run at once.
 */

import { execFile } from 'child_process';
import { promisify } from 'util';
import type { Limiter } from './check-types';

const execFileAsync = promisify(execFile);

export const PROCESS_TIMEOUT_MS = 10 * 60 * 1000;
const MAX_BUFFER = 100 * 1024 * 1024;

export interface CommandResult {
    status: number;
    /** Both streams merged — what a human reads. Never parse machine-readable output from this. */
    output: string;
    /**
     * stdout alone. Machine-readable output (`--showConfig` JSON) must be read
     * from here: a tool may print an unrelated warning to stderr, and the merged
     * `output` would then no longer parse.
     */
    stdout: string;
    stderr: string;
    durationMs: number;
    timedOut: boolean;
}

/** Runs a command; a non-zero exit or a timeout resolves into the result instead of rejecting. */
export async function runCommand(command: string, args: string[], cwd: string): Promise<CommandResult> {
    const startedAt = Date.now();

    try {
        const { stdout, stderr } = await execFileAsync(command, args, {
            cwd,
            timeout: PROCESS_TIMEOUT_MS,
            maxBuffer: MAX_BUFFER,
        });

        return {
            status: 0,
            output: joinCommandOutput(stdout, stderr),
            stdout: stdout ?? '',
            stderr: stderr ?? '',
            durationMs: Date.now() - startedAt,
            timedOut: false,
        };
    } catch (error) {
        const failure = error as NodeJS.ErrnoException & {
            stdout?: string;
            stderr?: string;
            code?: number | string;
            killed?: boolean;
        };

        return {
            status: typeof failure.code === 'number' ? failure.code : 1,
            output: joinCommandOutput(failure.stdout, failure.stderr) || failure.message,
            stdout: failure.stdout ?? '',
            stderr: failure.stderr ?? '',
            durationMs: Date.now() - startedAt,
            timedOut: failure.killed === true,
        };
    }
}

/** stdout with stderr appended on its own line, trimmed. */
function joinCommandOutput(stdout: string | undefined, stderr: string | undefined): string {
    return `${stdout ?? ''}${stderr ? `\n${stderr}` : ''}`.trim();
}

/** The copy-pasteable shell line that reproduces a tool run. */
export function formatCommand(cwd: string, args: string[]): string {
    const quote = (value: string): string => (/\s/.test(value) ? JSON.stringify(value) : value);

    return `cd ${quote(cwd)} && ${quote(process.execPath)} ${args.map(quote).join(' ')}`;
}

/** Runs all jobs with at most `limit` in flight; results keep the job order. */
export async function runPool<T>(jobs: Array<() => Promise<T>>, limit: number): Promise<T[]> {
    const results: T[] = new Array<T>(jobs.length);
    let nextIndex = 0;

    async function worker(): Promise<void> {
        while (nextIndex < jobs.length) {
            const jobIndex = nextIndex;

            nextIndex += 1;
            results[jobIndex] = await jobs[jobIndex]();
        }
    }

    await Promise.all(Array.from({ length: Math.max(1, Math.min(limit, jobs.length)) }, () => worker()));

    return results;
}

/**
 * A counting semaphore shared by every child process of one check run: at most
 * `capacity` limited jobs run at once, first come first served. The
 * per-extension pool alone cannot bound one extension's own fan-out.
 */
export function createLimiter(capacity: number): Limiter {
    const limit = Math.max(1, capacity);
    let active = 0;
    const waiting: Array<() => void> = [];

    return async <T>(job: () => Promise<T>): Promise<T> => {
        if (active < limit) {
            active += 1;
        } else {
            await new Promise<void>((resolve) => waiting.push(resolve));
        }

        try {
            return await job();
        } finally {
            // Hand the slot to the next waiter directly — decrementing first
            // would let a fresh caller and the woken waiter both claim it.
            const next = waiting.shift();

            if (next) {
                next();
            } else {
                active -= 1;
            }
        }
    };
}
