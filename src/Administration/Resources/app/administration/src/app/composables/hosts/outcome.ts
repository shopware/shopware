/**
 * @sw-package framework
 *
 * @experimental stableVersion:v6.9.0 feature:ADMIN_COMPOSITION_API_EXTENSION_SYSTEM
 */
import type { NotificationVariant } from '../../store/notification.store';

/**
 * One notification an outcome asks for.
 *
 * @private
 */
export type Message = {
    variant: 'success' | 'info' | 'warning' | 'error';
    /** A snippet key or text. Defaults to the variant's generic title. */
    title?: string;
    message: string;
};

/**
 * What the user sees after a run. Every action host shares these fields and extends them flat with
 * its own, such as `keepSelection` on the deletion host.
 *
 * @private
 */
export type Outcome = {
    /** Replaces core's success message. */
    successMessage?: string;
    /** Replaces core's error message, or is the message of a `stop()`. */
    errorMessage?: string;
    /** Shown in addition to the main message. */
    messages?: Message[];
};

/**
 * Extends {@link Outcome} with host-specific fields. Redefining a shared field is a type error, so a
 * plugin can rely on `errorMessage` meaning the same on every host.
 *
 * @private
 */
export type HostOutcome<TExtra extends Record<string, unknown>> = Outcome &
    TExtra & { [Key in keyof TExtra & keyof Outcome]: never };

/**
 * Merges the outcomes of one run: `messages` are concatenated in order, every other field is taken
 * from the last outcome that sets it. Two plugins setting the same field is reported, because only
 * one of them can win.
 *
 * @private
 */
export function mergeOutcomes<TOutcome extends Outcome>(
    hostId: string,
    coreOutcome: TOutcome | void,
    pluginOutcomes: TOutcome[],
): TOutcome {
    const merged = { ...(coreOutcome ?? {}), messages: [...(coreOutcome?.messages ?? [])] } as TOutcome & {
        messages: Message[];
    };
    const setByPlugin = new Set<string>();

    pluginOutcomes.forEach((outcome) => {
        Object.entries(outcome).forEach(([key, value]) => {
            if (value === undefined) {
                return;
            }

            if (key === 'messages') {
                merged.messages.push(...(value as Message[]));
                return;
            }

            if (setByPlugin.has(key)) {
                console.warn(`[host ${hostId}] Several plugins set "${key}". The last one wins.`);
            }

            setByPlugin.add(key);
            (merged as Record<string, unknown>)[key] = value;
        });
    });

    return merged;
}

/**
 * Shows an outcome as notifications.
 *
 * @private
 */
export function showOutcome(outcome: Outcome, status: 'success' | 'error' | 'stopped'): void {
    const notify = (variant: Message['variant'], message: string, title?: string) => {
        Shopware.Store.get('notification').createNotification({
            variant: variant as NotificationVariant,
            title: title ?? `global.default.${variant}`,
            message,
        });
    };

    if (status === 'success' && outcome.successMessage) {
        notify('success', outcome.successMessage);
    }

    if (status !== 'success' && outcome.errorMessage) {
        notify('error', outcome.errorMessage);
    }

    outcome.messages?.forEach(({ variant, title, message }) => notify(variant, message, title));
}
