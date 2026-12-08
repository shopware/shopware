/**
 * @internal
 * @sw-package framework
 */
export type CancelableInterceptionData = Record<string, unknown> & {
    cancel: boolean;
    tasks: Promise<unknown>[];
};

/**
 * Emits an interception before a request or a navigation through the given `emitInterception()`,
 * so `Shopware` and its test double share this implementation.
 *
 * @internal
 * @sw-package framework
 */
export default function emitCancelableInterception(
    emitInterception: (eventName: string, data: Record<string, unknown>) => Record<string, unknown>,
    eventName: string,
    data: Record<string, unknown>,
): CancelableInterceptionData | null {
    const result = emitInterception(eventName, { ...data, cancel: false, tasks: [] });

    return result.cancel ? null : result as CancelableInterceptionData;
}
