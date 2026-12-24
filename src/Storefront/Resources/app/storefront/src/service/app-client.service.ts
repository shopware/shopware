import MemoryStorage from 'src/helper/storage/memory-storage.helper';
import CookieStorageHelper from 'src/helper/storage/cookie-storage.helper';

/** Same cookie as `CheckoutTestMode::MARKER_COOKIE` in the core. */
const TEST_SESSION_MARKER_COOKIE = 'sw-test-session';

/**
 * @sw-package framework
 */
export default class AppClientService {
    private readonly name: string;
    private storage: Storage;

    constructor(name: string) {
        this.name = name;

        try {
            this.storage = window.sessionStorage;
        } catch (e) {
            this.storage = new MemoryStorage();
        }
    }

    get(url: RequestInfo, options: RequestInit = {}) {
        options.method = 'GET';

        return this.request(url, options);
    }

    post(url: RequestInfo, options: RequestInit = {}) {
        options.method = 'POST';

        return this.request(url, options);
    }

    patch(url: RequestInfo, options: RequestInit = {}) {
        options.method = 'PATCH';

        return this.request(url, options);
    }

    delete(url: RequestInfo, options: RequestInit = {}) {
        options.method = 'DELETE';

        return this.request(url, options);
    }

    /**
     * Resets the token for the current app. This will force the next request to fetch a new token.
     */
    reset(): void {
        this.storage.removeItem(this.getStorageKey(true));
        this.storage.removeItem(this.getStorageKey(false));
    }

    /**
     * A test session's token carries the `testMode` claim, so it is cached under its own key.
     */
    // @ts-ignore
    private getStorageKey(isTestSession = !!CookieStorageHelper.getItem(TEST_SESSION_MARKER_COOKIE)): string {
        const key = `app-system.${this.name}`;

        return isTestSession ? `${key}.test-session` : key;
    }

    private async getHeaders() {
        const key = this.getStorageKey();
        if (!this.storage.getItem(key)) {
            const data = await this.fetchHeaders();

            // the response also syncs the marker cookie, so the key may have changed
            this.storage.setItem(this.getStorageKey(), JSON.stringify(data));

            return data.headers;
        }

        const data = JSON.parse(this.storage.getItem(key));

        // eslint-disable-next-line @typescript-eslint/no-unsafe-argument
        if (new Date(data.expires) < new Date()) {
            this.storage.removeItem(key);

            return await this.getHeaders();
        }

        return data.headers;
    }

    private async fetchHeaders(): Promise<{ headers: { [key: string]: string }, expires: string }> {
        const url = window['router']['frontend.app-system.generate-token'].replace('Placeholder', encodeURIComponent(this.name));
        // eslint-disable-next-line @typescript-eslint/no-unsafe-argument
        const response = await fetch(url, {
            method: 'POST',
        });

        if (!response.ok) {
            throw new Error(`Error while fetching token, got status code: ${response.status} with response ${await response.text()}`);
        }

        const data = await response.json() as { token: string, shopId: string, expires: string };

        return {
            headers: {
                'shopware-app-token': data.token,
                'shopware-app-shop-id': data.shopId,
            },
            expires: data.expires,
        };
    }

    private async request(url: RequestInfo, options: RequestInit) {
        if (!options.headers) {
            options.headers = {};
        }

        options.headers = {...options.headers, ...await this.getHeaders()};

        return fetch(url, options);
    }
}
