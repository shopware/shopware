import { reactive } from 'vue';
import type { ReaderPayload } from './spec-model-plugin.ts';

export type Route =
    | { view: 'overview' }
    | { view: 'gaps' }
    | { view: 'domain'; name: string }
    | { view: 'spec'; id: string; target: string | null };

export const state = reactive({
    payload: null as ReaderPayload | null,
    error: null as string | null,
    route: parseRoute(),
    filter: '',
    toast: '',
    /** Bumped on every live update, so pages can tell a refresh from navigation */
    revision: 0,
});

export function parseRoute(): Route {
    const [view, name, target] = location.hash
        .replace(/^#\/?/, '')
        .split('/')
        .map((part) => decodeURIComponent(part));

    if (view === 'gaps') {
        return { view: 'gaps' };
    }

    if (view === 'domain' && name) {
        return { view: 'domain', name };
    }

    if (view === 'spec' && name) {
        return { view: 'spec', id: name, target: target || null };
    }

    return { view: 'overview' };
}

export async function load(rescan = false): Promise<void> {
    try {
        const response = await fetch(rescan ? '/api/model?rescan' : '/api/model');
        if (!response.ok) {
            throw new Error(await response.text());
        }

        state.payload = (await response.json()) as ReaderPayload;
        state.error = null;
        state.revision++;
    } catch (error) {
        state.error = (error as Error).message;
    }
}

let toastTimer: number | undefined;

export function showToast(message: string): void {
    state.toast = message;
    window.clearTimeout(toastTimer);
    toastTimer = window.setTimeout(() => {
        state.toast = '';
    }, 2500);
}

export function startLiveUpdates(): void {
    window.addEventListener('hashchange', () => {
        state.route = parseRoute();
    });

    let reloadTimer: number | undefined;

    import.meta.hot?.on('specs:changed', (data: { file: string }) => {
        window.clearTimeout(reloadTimer);
        reloadTimer = window.setTimeout(async () => {
            await load();
            showToast(`Updated ${data.file}`);
        }, 150);
    });
}

const PREFIX = 'spec-reader:';

/** Per-browser conveniences; the reader works without them */
export function preference(key: string): string | null {
    try {
        return window.localStorage.getItem(PREFIX + key);
    } catch {
        return null;
    }
}

export function remember(key: string, value: string): void {
    try {
        window.localStorage.setItem(PREFIX + key, value);
    } catch {
        // Ignore unavailable storage.
    }
}
