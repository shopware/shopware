import type { PropType } from 'vue';
import useNotification from 'src/app/composables/use-notification';
import type { TestSession } from '../../service/test-session.api.service';
import template from './sw-sales-channel-test-mode-modal.html.twig';
import './sw-sales-channel-test-mode-modal.scss';

type TestSessionDomain = TestSession['domains'][number];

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

    emits: ['modal-close'],

    props: {
        salesChannel: {
            type: Object as PropType<Entity<'sales_channel'>>,
            required: true,
        },
    },

    data(): {
        session: TestSession | null;
        isLoading: boolean;
        hasSessionError: boolean;
    } {
        return {
            session: null,
            isLoading: false,
            hasSessionError: false,
        };
    },

    computed: {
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

            await this.createSession();
        },

        async createSession(): Promise<void> {
            this.isLoading = true;

            try {
                this.session = await this.testSessionApiService.create(this.salesChannel.id);
            } catch {
                this.hasSessionError = true;
                useNotification().createNotificationError({
                    message: this.$t('sw-sales-channel.detail.testMode.modal.notificationError'),
                });
            } finally {
                this.isLoading = false;
            }
        },

        // Posts the token in a form, so it never ends up in a URL, the browser history or access logs.
        // It submits right in the click handler, because browsers block new tabs that open later.
        onOpenDomain(domain: TestSessionDomain, token: string): void {
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = domain.startUrl;
            form.target = '_blank';
            form.setAttribute('rel', 'noopener');

            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'token';
            input.value = token;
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
