import type { ContentSystemLayoutOverviewKind } from 'src/core/service/api/content-system-layout-overview.api.service';
import template from './sw-experience-studio-overview-create-modal.html.twig';
import './sw-experience-studio-overview-create-modal.scss';

const { Criteria } = Shopware.Data;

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

const MAX_NAME_LENGTH = 255;

/**
 * The create action of the Overview. It shows the create wizard of the editor, so a layout is created in the same
 * dialog everywhere. The kind of the current view is selected at first. A page also needs the URL and the
 * storefronts of its landing page.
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
            isCreating: false,
            hasCreateError: false,
        };
    },

    computed: {
        typeOptions(): { value: ContentSystemLayoutOverviewKind; label: string; icon: string }[] {
            return KINDS.map((kind) => ({
                value: kind,
                label: this.$t(`sw-experience-studio.createWizard.layoutTypes.${kind}`),
                icon: KIND_ICONS[kind],
            }));
        },

        isPage(): boolean {
            return this.selectedKind === 'landing_page';
        },

        isValid(): boolean {
            return (
                this.name.trim().length <= MAX_NAME_LENGTH &&
                (!this.isPage || (this.url.trim() !== '' && this.salesChannelIds.length > 0))
            );
        },
    },

    created() {
        void this.loadSalesChannels();
    },

    methods: {
        async loadSalesChannels(): Promise<void> {
            const criteria = new Criteria(1, 500);
            criteria.addSorting(Criteria.sort('name', 'ASC'));

            try {
                const salesChannels = await Shopware.Service('repositoryFactory').create('sales_channel').search(criteria);

                this.salesChannelOptions = salesChannels.map((salesChannel) => ({
                    value: salesChannel.id,
                    label: salesChannel.translated?.name ?? salesChannel.name ?? salesChannel.id,
                }));
            } catch {
                this.salesChannelOptions = [];
            }
        },

        onCancel(): void {
            if (!this.isCreating) {
                this.$emit('close');
            }
        },

        async create(): Promise<void> {
            this.hasCreateError = false;

            if (!this.isValid || this.isCreating || this.selectedKind === null) {
                return;
            }

            this.isCreating = true;

            try {
                const created = await Shopware.Service('contentSystemLayoutOverviewService').create({
                    name: this.name.trim(),
                    kind: this.selectedKind,
                    ...(this.isPage ? { url: this.url.trim(), salesChannelIds: this.salesChannelIds } : {}),
                });

                this.$emit('created', created.id);
            } catch {
                this.hasCreateError = true;
            } finally {
                this.isCreating = false;
            }
        },
    },
});
