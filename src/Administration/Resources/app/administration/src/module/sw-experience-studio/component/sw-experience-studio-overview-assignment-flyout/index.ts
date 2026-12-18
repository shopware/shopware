import type CriteriaType from 'src/core/data/criteria.data';
import useNotification from 'src/app/composables/use-notification';
import type { ContentSystemLayoutOverviewItem } from 'src/core/service/api/content-system-layout-overview.api.service';
import { LAYOUT_OVERVIEW_ERROR, getLayoutOverviewErrorCode } from '../../util/layout-overview-error.util';
import template from './sw-experience-studio-overview-assignment-flyout.html.twig';
import './sw-experience-studio-overview-assignment-flyout.scss';

const { Criteria } = Shopware.Data;

const SNIPPETS = 'sw-experience-studio.overview.assignment';

// The most products or categories the flyout names that keep a different template in a single sales channel.
const MAX_OTHER_TEMPLATES = 25;

// The select while its result list is open.
const OPEN_SELECT = '.sw-select__selection[aria-expanded="true"]';

/** A product or category of the template that keeps a different template in a single sales channel. */
interface OtherTemplate {
    id: string;
    name: string;
    layout: string;
    salesChannel: string;
}

interface AssignmentRow {
    id: string;
    product?: { name?: string | null; translated?: { name?: string | null } } | null;
    category?: { name?: string | null; translated?: { name?: string | null } } | null;
    contentLayout?: { name?: string | null } | null;
    salesChannel?: { name?: string | null; translated?: { name?: string | null } } | null;
}

/**
 * The products of a product template, or the categories of a category template, in a flyout below their row in the
 * details of the Overview. The merchant selects the products or categories that use the template in all sales
 * channels, and saves the changes together. A product or category of a different template changes to this template.
 *
 * The select loads the selected entities with its criteria, which leaves out the categories that are only a link, and
 * tells only those in its value. So the flyout takes each product or category the merchant adds or removes from the
 * events of the select, and never the whole value: an assignment that the select does not show stays.
 *
 * A product or category keeps the template it has in a single sales channel. The flyout names the products or
 * categories of the template that do, with their template and sales channel.
 *
 * The flyout takes the focus when it opens, and Escape closes it. While the result list of the select is open, Escape
 * only closes the list, so the merchant keeps the selection.
 *
 * After the save it emits `saved` with the id of the template. When a different user deleted the template in the
 * meantime, it says so and emits `items-changed`, so the Overview shows the current list. Another failure keeps the
 * flyout open with the reason, and nothing changes.
 *
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: ['repositoryFactory'],

    props: {
        /** A product template or a category template. */
        item: {
            type: Object as PropType<ContentSystemLayoutOverviewItem>,
            required: true,
        },
        /** The row of the details that the flyout opens below, as wide as the row. */
        anchorElement: {
            type: Object as PropType<HTMLElement | null>,
            required: false,
            default: null,
        },
    },

    emits: [
        'saved',
        'items-changed',
        'close',
    ],

    data() {
        return {
            /** The products or categories that use the template in all sales channels, as the server has them. */
            assignedIds: [] as string[],
            selectedIds: [] as string[],
            isLoading: true,
            /** Without the current assignments, a selection would not show what the save changes. */
            hasLoadError: false,
            isSaving: false,
            errorSnippet: null as string | null,
            otherTemplates: [] as OtherTemplate[],
            otherTemplateTotal: 0,
        };
    },

    computed: {
        entity(): 'product' | 'category' {
            return this.item.kind === 'category' ? 'category' : 'product';
        },

        /** The end of the snippet keys that differ for products and categories. */
        kindSuffix(): 'Products' | 'Categories' {
            return this.entity === 'category' ? 'Categories' : 'Products';
        },

        title(): string {
            return this.$t(`${SNIPPETS}.title${this.kindSuffix}`);
        },

        description(): string {
            return this.$t(`${SNIPPETS}.description${this.kindSuffix}`);
        },

        label(): string {
            return this.$t(`${SNIPPETS}.label${this.kindSuffix}`);
        },

        entityRepository() {
            return this.repositoryFactory.create(this.entity);
        },

        /** The same choice as the assignment in the editor: a category that is only a link shows no layout. */
        entityCriteria(): CriteriaType {
            // The select loads its results 25 at a time. It loads the selected entities by their ids, which loads
            // all of them, but with this filter. The criteria does not change with the selection, so the select keeps
            // its search while the merchant picks.
            const criteria = new Criteria(1, 25);

            if (this.entity === 'category') {
                criteria.addFilter(Criteria.not('AND', [Criteria.equals('type', 'link')]));
            }

            return criteria;
        },

        addedIds(): string[] {
            return this.selectedIds.filter((id) => !this.assignedIds.includes(id));
        },

        removedIds(): string[] {
            return this.assignedIds.filter((id) => !this.selectedIds.includes(id));
        },

        hasChanges(): boolean {
            return this.addedIds.length > 0 || this.removedIds.length > 0;
        },

        isSelectionDisabled(): boolean {
            return this.isLoading || this.hasLoadError || this.isSaving;
        },

        /** The number of products or categories with a different template that the flyout does not name. */
        moreOtherTemplates(): number {
            return Math.max(0, this.otherTemplateTotal - this.otherTemplates.length);
        },
    },

    created(): void {
        void this.loadAssignments();
    },

    mounted(): void {
        // The flyout is at the end of the page, so without the focus a keyboard user would not reach it.
        void this.$nextTick(() => (this.$refs.panel as HTMLElement | undefined)?.focus());
    },

    methods: {
        async loadAssignments(): Promise<void> {
            try {
                this.assignedIds = await this.fetchAssignedIds();
                this.selectedIds = [...this.assignedIds];
            } catch {
                this.hasLoadError = true;
                this.errorSnippet = `${SNIPPETS}.loadFailed`;

                return;
            } finally {
                this.isLoading = false;
            }

            await this.loadOtherTemplates();
        },

        /**
         * The products or categories of the template that have a different template in a single sales channel. They
         * are only a hint, so the flyout names none when it cannot load them.
         */
        async loadOtherTemplates(): Promise<void> {
            if (this.assignedIds.length === 0) {
                return;
            }

            const criteria = new Criteria(1, MAX_OTHER_TEMPLATES);
            criteria.addFilter(Criteria.equalsAny(`${this.entity}Id`, this.assignedIds));
            criteria.addFilter(Criteria.not('AND', [Criteria.equals('salesChannelId', null)]));
            criteria.addFilter(Criteria.not('AND', [Criteria.equals('contentLayoutId', this.item.id)]));
            criteria.addAssociation(this.entity);
            criteria.addAssociation('contentLayout');
            criteria.addAssociation('salesChannel');

            try {
                const rows = await this.repositoryFactory
                    .create(`${this.entity}_content_layout`)
                    .search(criteria, { ...Shopware.Context.api, inheritance: true });
                const entries = Array.from(rows as Iterable<AssignmentRow>);

                this.otherTemplates = entries.map((row) => {
                    const entity = row[this.entity];

                    return {
                        id: row.id,
                        name: entity?.translated?.name ?? entity?.name ?? '',
                        layout: row.contentLayout?.name ?? '',
                        salesChannel: row.salesChannel?.translated?.name ?? row.salesChannel?.name ?? '',
                    };
                });
                this.otherTemplateTotal = rows.total ?? entries.length;
            } catch {
                this.otherTemplates = [];
                this.otherTemplateTotal = 0;
            }
        },

        /** The products or categories that use the template in all sales channels. */
        async fetchAssignedIds(): Promise<string[]> {
            const criteria = new Criteria(1, null);
            criteria.addFilter(Criteria.equals('contentLayoutId', this.item.id));
            criteria.addFilter(Criteria.equals('salesChannelId', null));
            criteria.setTotalCountMode(0);

            if (this.entity === 'category') {
                const rows = await this.repositoryFactory
                    .create('category_content_layout')
                    .search(criteria, Shopware.Context.api);

                return rows.map((row) => row.categoryId);
            }

            const rows = await this.repositoryFactory
                .create('product_content_layout')
                .search(criteria, Shopware.Context.api);

            return rows.map((row) => row.productId);
        },

        onAddEntity(entity: { id: string }): void {
            if (!this.selectedIds.includes(entity.id)) {
                this.selectedIds = [
                    ...this.selectedIds,
                    entity.id,
                ];
            }
        },

        onRemoveEntity(entity: { id: string }): void {
            this.selectedIds = this.selectedIds.filter((id) => id !== entity.id);
        },

        onCancel(): void {
            if (!this.isSaving) {
                this.$emit('close');
            }
        },

        /**
         * Runs before the select gets the key, because the select closes its result list on Escape and the list then
         * looks closed when the key reaches the flyout.
         */
        onEscape(event: KeyboardEvent): void {
            if (event.target instanceof Element && event.target.closest(OPEN_SELECT) !== null) {
                return;
            }

            event.stopPropagation();
            this.onCancel();
        },

        async save(): Promise<void> {
            if (!this.hasChanges || this.isSelectionDisabled) {
                return;
            }

            this.errorSnippet = null;
            this.isSaving = true;

            try {
                await Shopware.Service('contentSystemLayoutOverviewService').changeAssignments(this.item.id, {
                    assign: this.addedIds,
                    unassign: this.removedIds,
                });

                useNotification().createNotificationSuccess({
                    message: this.$t(`${SNIPPETS}.saved`, { name: this.item.name }),
                });
                this.$emit('saved', this.item.id);
            } catch (error) {
                this.onSaveFailed(getLayoutOverviewErrorCode(error));
            } finally {
                this.isSaving = false;
            }
        },

        /**
         * A different user deleted the template: the Overview shows the current list. Any other failure changed
         * nothing, and the merchant can try again or cancel.
         */
        onSaveFailed(code: string | null): void {
            if (code === LAYOUT_OVERVIEW_ERROR.layoutNotFound) {
                useNotification().createNotificationWarning({
                    message: this.$t('sw-experience-studio.overview.itemMenu.notFound', { name: this.item.name }),
                });
                this.$emit('items-changed');

                return;
            }

            this.errorSnippet =
                code === LAYOUT_OVERVIEW_ERROR.missingPrivilege ? `${SNIPPETS}.notAllowed` : `${SNIPPETS}.failed`;
        },
    },
});
