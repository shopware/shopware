/**
 * @internal
 * @sw-package framework
 */
export type CancelableInterceptionData = Record<string, unknown> & {
    cancel: boolean;
    tasks: Promise<unknown>[];
};

type EmitInterception = (eventName: string, data: Record<string, unknown>) => Record<string, unknown>;

/**
 * Emits an interception before a request or a navigation through the given `emitInterception()`,
 * so `Shopware` and its test double share this implementation.
 *
 * @internal
 * @sw-package framework
 */
export default function emitCancelableInterception(
    emitInterception: EmitInterception,
    eventName: string,
    data: Record<string, unknown>,
): CancelableInterceptionData | null {
    const result = emitInterception(eventName, { ...data, cancel: false, tasks: [] });

    return result.cancel ? null : result as CancelableInterceptionData;
}

/**
 * Emits like `emitCancelableInterception()` and waits for the tasks of the interceptors.
 * `Promise.all()` rejects tasks that are no list, so tasks assigned instead of pushed fail instead of being skipped.
 *
 * @internal
 * @sw-package framework
 */
export async function awaitCancelableInterception(
    emitInterception: EmitInterception,
    eventName: string,
    data: Record<string, unknown>,
): Promise<CancelableInterceptionData | null> {
    const result = emitCancelableInterception(emitInterception, eventName, data);

    if (result) {
        await Promise.all(result.tasks);
    }

    return result;
}
