import type { PropType } from 'vue';
import useNotification from 'src/app/composables/use-notification';
import type { TestSession } from '../../service/test-session.api.service';
import template from './sw-sales-channel-test-mode-modal.html.twig';
import './sw-sales-channel-test-mode-modal.scss';

type TestSessionDomain = TestSession['domains'][number];

// The session of an earlier opening is reused only with this much lifetime left, so it lasts while the modal is open
const REUSE_MIN_LIFETIME_MS = 60_000;

// The token is posted only with this much lifetime left, so it does not expire on its way to the Storefront
const OPEN_MIN_LIFETIME_MS = 5_000;

function hasLifetimeLeft(session: TestSession, minLifetime: number): boolean {
    return Date.parse(session.expiresAt) - Date.now() > minLifetime;
}

// The token goes to web URLs only, never to another scheme, such as javascript:
function isWebUrl(url: string): boolean {
    try {
        const { protocol } = new URL(url);

        return protocol === 'http:' || protocol === 'https:';
    } catch {
        return false;
    }
}

/**
 * Starts a test session in the Storefront of a sales channel, on the domain the user opens.
 *
 * @sw-package checkout
 *
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: ['testSessionApiService'],

    emits: ['modal-close', 'update:testSession'],

    props: {
        salesChannel: {
            type: Object as PropType<Entity<'sales_channel'>>,
            required: true,
        },

        // The session of an earlier opening, reused until it expires
        testSession: {
            type: Object as PropType<TestSession | null>,
            required: false,
            default: null,
        },
    },

    data(): {
        session: TestSession | null;
        checksExpiry: boolean;
        isLoading: boolean;
        hasSessionError: boolean;
    } {
        return {
            session: null,
            // False when even a new session looks expired, because the browser clock is ahead of the server clock.
            // Then only the Storefront can tell whether the token is still valid.
            checksExpiry: true,
            isLoading: false,
            hasSessionError: false,
        };
    },

    computed: {
        // The modal opens only for saved sales channels, whose translated name the API always fills
        salesChannelName(): string | undefined {
            return this.salesChannel.translated?.name;
        },

        // The Storefront serves only sales channels that are saved as active
        isSalesChannelActive(): boolean {
            return !!this.salesChannel.getOrigin().active;
        },

        // In maintenance mode, the Storefront starts a test session only for IP addresses on the allowlist
        isSalesChannelInMaintenance(): boolean {
            return !!this.salesChannel.getOrigin().maintenance;
        },

        // The Storefront serves only saved domains
        hasDomains(): boolean {
            return !!this.salesChannel.getOrigin().domains?.length;
        },

        // The session lists only domains with a web URL
        showNoDomains(): boolean {
            return !this.isLoading && (!this.hasDomains || this.session?.domains.length === 0);
        },

        showDomains(): boolean {
            return !this.isLoading && (this.session?.domains.length ?? 0) > 0;
        },

        // Language and currency of each domain as the Domains card shows them, keyed by domain id.
        // They come from the saved sales channel, like the domains of the session, so an unsaved edit does not relabel a domain.
        domainLabels(): Record<string, string> {
            const labels: Record<string, string> = {};

            this.salesChannel.getOrigin().domains?.forEach((domain) => {
                labels[domain.id] = [domain.language?.name, domain.currency?.translated?.name]
                    .filter((part) => !!part)
                    .join(' · ');
            });

            return labels;
        },

        // Without a session, the modal has no domains to list. A failed renewal keeps the domains of the expired session.
        showSessionError(): boolean {
            return !this.isLoading && this.hasSessionError && !this.session;
        },

        dateFilter() {
            return Shopware.Filter.getByName('date');
        },
    },

    created(): void {
        void this.createdComponent();
    },

    methods: {
        async createdComponent(): Promise<void> {
            if (!this.isSalesChannelActive || !this.hasDomains) {
                return;
            }

            if (this.testSession && hasLifetimeLeft(this.testSession, REUSE_MIN_LIFETIME_MS)) {
                this.session = this.testSession;

                return;
            }

            await this.createSession();
        },

        async createSession(): Promise<boolean> {
            this.isLoading = true;
            this.hasSessionError = false;

            try {
                const session = await this.testSessionApiService.create(this.salesChannel.id);

                this.session = session;
                this.checksExpiry = hasLifetimeLeft(session, OPEN_MIN_LIFETIME_MS);
                this.$emit('update:testSession', session);

                return true;
            } catch {
                this.hasSessionError = true;
                useNotification().createNotificationError({
                    message: this.$t('sw-sales-channel.detail.testMode.modal.notificationError'),
                });

                return false;
            } finally {
                this.isLoading = false;
            }
        },

        async renewSession(): Promise<void> {
            if (await this.createSession()) {
                useNotification().createNotificationInfo({
                    message: this.$t('sw-sales-channel.detail.testMode.modal.notificationRenewed'),
                });
            }
        },

        canOpenDomain(domain: TestSessionDomain): boolean {
            return isWebUrl(domain.startUrl);
        },

        // Posts the token in a form, so it never ends up in a URL, the browser history or access logs.
        // It submits right in the click handler, because browsers block new tabs that open later.
        onOpenDomain(domain: TestSessionDomain): void {
            if (!this.session || !this.canOpenDomain(domain)) {
                return;
            }

            // An expired token starts no test session, so the new tab would place live orders.
            // The user opens the domain again with the new token, because a tab opened after the request would be blocked.
            if (this.checksExpiry && !hasLifetimeLeft(this.session, OPEN_MIN_LIFETIME_MS)) {
                void this.renewSession();

                return;
            }

            const form = document.createElement('form');
            form.method = 'POST';
            form.action = domain.startUrl;
            form.target = '_blank';
            form.setAttribute('rel', 'noopener');

            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'token';
            input.value = this.session.token;
            form.appendChild(input);

            document.body.appendChild(form);
            form.submit();
            form.remove();
        },

        onModalRootChange(isOpen: boolean): void {
            if (!isOpen) {
                this.$emit('modal-close');
            }
        },
    },
});
