import useNotification from 'src/app/composables/use-notification';
import type { ContentSystemLayoutOverviewKind } from 'src/core/service/api/content-system-layout-overview.api.service';
import { LAYOUT_OVERVIEW_MAX_NAME_LENGTH } from '../../util/layout-overview.util';
import { LAYOUT_OVERVIEW_ERROR, getLayoutOverviewErrorCode } from '../../util/layout-overview-error.util';
import { KIND_SNIPPETS } from '../../util/layout-overview-filter.util';
import template from './sw-experience-studio-overview-create-modal.html.twig';
import './sw-experience-studio-overview-create-modal.scss';

const { Criteria } = Shopware.Data;

// The most characters the server takes for the URL of a page.
const MAX_URL_LENGTH = 255;

// The order of the create dialog of the canvas, which lists the layout types as the server names them.
const KINDS: ContentSystemLayoutOverviewKind[] = [
    'category',
    'product',
    'landing_page',
];

const KIND_ICONS: Record<ContentSystemLayoutOverviewKind, string> = {
    product: 'regular-products',
    category: 'regular-sitemap',
    landing_page: 'regular-dashboard',
};

/**
 * The create action of the Overview. It shows the create wizard of the editor, so a layout is created in the same
 * dialog everywhere. The kind of the current view is selected at first. A page also needs the URL and the sales
 * channels of its landing page. They are all sales channels, as in the landing page detail, because a headless sales
 * channel also delivers a landing page through the Store API. After the create, it tells the merchant that it created
 * the item.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        kind: {
            type: String as PropType<ContentSystemLayoutOverviewKind | null>,
            required: false,
            default: null,
        },
    },

    emits: [
        'created',
        'close',
    ],

    data() {
        return {
            selectedKind: this.kind,
            name: '',
            url: '',
            salesChannelIds: [] as string[],
            salesChannelOptions: [] as { value: string; label: string }[],
            hasSalesChannelError: false,
            /** Only a page needs the sales channels, so they are loaded once the kind is a page. */
            hasRequestedSalesChannels: false,
            isCreating: false,
            /** Why the create failed, when the failure belongs to no field. */
            createErrorSnippet: null as string | null,
            /** The name that the server rejected, because an item has it already. */
            takenName: null as string | null,
        };
    },

    computed: {
        typeOptions(): { value: ContentSystemLayoutOverviewKind; label: string; icon: string }[] {
            return KINDS.map((kind) => ({
                value: kind,
                // The names of the Overview: a page is the layout, and its landing page shows it.
                label: this.$t(KIND_SNIPPETS[kind]),
                icon: KIND_ICONS[kind],
            }));
        },

        isPage(): boolean {
            return this.selectedKind === 'landing_page';
        },

        /** Why the name cannot be used. A name the server rejected stays an error until the merchant changes it. */
        nameError(): string | null {
            if (this.name.trim().length > LAYOUT_OVERVIEW_MAX_NAME_LENGTH) {
                return this.$t('sw-experience-studio.overview.create.nameTooLong');
            }

            if (this.takenName !== null && this.takenName === this.name.trim()) {
                return this.$t('sw-experience-studio.overview.create.error.nameNotUnique');
            }

            return null;
        },

        urlError(): string | null {
            if (this.url.trim().length > MAX_URL_LENGTH) {
                return this.$t('sw-experience-studio.overview.create.urlTooLong');
            }

            return null;
        },

        isValid(): boolean {
            return (
                this.nameError === null &&
                (!this.isPage || (this.url.trim() !== '' && this.urlError === null && this.salesChannelIds.length > 0))
            );
        },
    },

    watch: {
        isPage: {
            immediate: true,
            handler(isPage: boolean): void {
                if (isPage && !this.hasRequestedSalesChannels) {
                    this.hasRequestedSalesChannels = true;
                    void this.loadSalesChannels();
                }
            },
        },
    },

    methods: {
        async loadSalesChannels(): Promise<void> {
            const criteria = new Criteria(1, 500);
            criteria.addSorting(Criteria.sort('name', 'ASC'));
            criteria.setTotalCountMode(0);

            this.hasSalesChannelError = false;

            try {
                const salesChannels = await Shopware.Service('repositoryFactory').create('sales_channel').search(criteria);

                this.salesChannelOptions = salesChannels.map((salesChannel) => ({
                    value: salesChannel.id,
                    label: salesChannel.translated?.name ?? salesChannel.name ?? salesChannel.id,
                }));
            } catch {
                this.salesChannelOptions = [];
                this.hasSalesChannelError = true;
            }
        },

        onCancel(): void {
            if (!this.isCreating) {
                this.$emit('close');
            }
        },

        async create(): Promise<void> {
            this.createErrorSnippet = null;

            if (!this.isValid || this.isCreating || this.selectedKind === null) {
                return;
            }

            this.isCreating = true;

            try {
                const name = this.name.trim();
                const created = await Shopware.Service('contentSystemLayoutOverviewService').create({
                    name,
                    kind: this.selectedKind,
                    ...(this.isPage ? { url: this.url.trim(), salesChannelIds: this.salesChannelIds } : {}),
                });

                useNotification().createNotificationSuccess({
                    message: this.$t('sw-experience-studio.overview.create.created', { name }),
                });
                this.$emit('created', created.id);
            } catch (error) {
                const code = getLayoutOverviewErrorCode(error);

                if (code === LAYOUT_OVERVIEW_ERROR.layoutNameNotUnique) {
                    this.takenName = this.name.trim();
                } else {
                    this.createErrorSnippet =
                        code === LAYOUT_OVERVIEW_ERROR.missingPrivilege
                            ? 'sw-experience-studio.overview.create.error.notAllowed'
                            : 'sw-experience-studio.overview.create.error.failed';
                }
            } finally {
                this.isCreating = false;
            }
        },
    },
});
