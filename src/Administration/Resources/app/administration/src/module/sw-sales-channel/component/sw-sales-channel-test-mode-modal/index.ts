import type { PropType } from 'vue';
import type { TestSession } from '../../service/test-session.api.service';
import template from './sw-sales-channel-test-mode-modal.html.twig';
import './sw-sales-channel-test-mode-modal.scss';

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
        // The Storefront only knows the saved sales channel, so these checks ignore unsaved edits
        isSalesChannelActive(): boolean {
            return !!this.salesChannel.getOrigin().active;
        },

        isSalesChannelInMaintenance(): boolean {
            return !!this.salesChannel.getOrigin().maintenance;
        },

        // Only domains with a web URL open a Storefront, labelled with language and currency like in the Domains card
        domains(): { id: string; url: string; label: string }[] {
            return Array.from(this.salesChannel.getOrigin().domains ?? [])
                .filter(({ url }) => /^https?:\/\//.test(url))
                .sort((a, b) => a.url.localeCompare(b.url))
                .map(({ id, url, language, currency }) => ({
                    id,
                    url,
                    label: [language?.name, currency?.translated?.name].filter((part) => !!part).join(' · '),
                }));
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
            if (!this.isSalesChannelActive || !this.domains.length) {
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
            } finally {
                this.isLoading = false;
            }
        },

        // Posts the token in a form, so it never ends up in a URL, the browser history or access logs.
        // Submits right in the click, because browsers block new tabs that open later.
        onOpenDomain(domainUrl: string, token: string): void {
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = `${domainUrl.replace(/\/+$/, '')}/test-session/start`;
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
