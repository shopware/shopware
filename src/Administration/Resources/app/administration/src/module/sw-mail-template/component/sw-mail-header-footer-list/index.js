import template from './sw-mail-header-footer-list.html.twig';

const { Mixin } = Shopware;
const { Criteria } = Shopware.Data;

/**
 * @sw-package after-sales
 */
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: ['repositoryFactory', 'acl'],

    mixins: [Mixin.getByName('listing'), Mixin.getByName('notification')],

    props: {
        /**
         * @deprecated tag:v6.8.0 - Will be removed.
         */
        searchTerm: {
            type: String,
            required: false,
            default: '',
            deprecated: {
                version: 'v6.8.0.0',
                comment: 'Will be removed without replacement.',
            },
        },
    },

    data() {
        return {
            mailHeaderFooters: null,
            showDeleteModal: null,
            isLoading: false,
        };
    },

    computed: {
        mailHeaderFooterRepository() {
            return this.repositoryFactory.create('mail_header_footer');
        },

        skeletonItemAmount() {
            return this.mailHeaderFooters && this.mailHeaderFooters.length !== 0 ? this.mailHeaderFooters.length : 3;
        },

        showListing() {
            return !!this.mailHeaderFooters && this.mailHeaderFooters.length !== 0;
        },

        /** @deprecated tag:v6.8.0 - Will be removed, use Shopware.Filter.getByName('asset') instead. */
        assetFilter() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                "sw-mail-header-footer-list.assetFilter is deprecated. Use Shopware.Filter.getByName('asset') instead.",
            );

            return Shopware.Filter.getByName('asset');
        },
    },

    watch: {
        /**
         * @deprecated tag:v6.8.0 - Will be removed together with searchTerm prop.
         */
        searchTerm() {
            this.getList();
        },
    },

    methods: {
        onEdit(mailHeaderFooter) {
            if (mailHeaderFooter?.id) {
                this.$router.push({
                    name: 'sw.mail.template.detail_head_foot',
                    params: {
                        id: mailHeaderFooter.id,
                    },
                });
            }
        },

        getList() {
            this.isLoading = true;

            const criteria = new Criteria(this.page, this.limit);
            criteria.addAssociation('salesChannels').addSorting(Criteria.sort('name'));

            const searchTerm = this.feature.isActive('V6_8_0_0') ? this.term : this.searchTerm;
            if (searchTerm) {
                criteria.setTerm(searchTerm);
            }

            this.mailHeaderFooterRepository.search(criteria).then((items) => {
                this.total = items.total;
                this.mailHeaderFooters = items;
                this.isLoading = false;

                return this.mailHeaderFooters;
            });
        },

        getListColumns() {
            return [
                {
                    property: 'name',
                    dataIndex: 'name',
                    label: 'sw-mail-header-footer.list.columnName',
                    allowResize: true,
                    routerLink: 'sw.mail.template.detail_head_foot',
                    primary: true,
                },
                {
                    property: 'description',
                    dataIndex: 'description',
                    label: 'sw-mail-header-footer.list.columnDescription',
                    allowResize: true,
                },
                {
                    property: 'salesChannels.name',
                    dataIndex: 'salesChannels.name',
                    label: 'sw-mail-header-footer.list.columnSalesChannels',
                    allowResize: true,
                    sortable: false,
                },
            ];
        },

        getSalesChannelsString(item) {
            if (typeof item.salesChannels === 'undefined') {
                return '';
            }
            let salesChannels = '';

            item.salesChannels.forEach((salesChannel) => {
                if (salesChannels !== '') {
                    salesChannels += ', ';
                }
                salesChannels += `${salesChannel.translated.name}`;
            });

            if (item.salesChannels.length >= 5) {
                salesChannels += '...';
            }

            return salesChannels;
        },

        onDuplicate(id) {
            this.mailHeaderFooterRepository.clone(id).then((mailHeaderFooter) => {
                this.$router.push({
                    name: 'sw.mail.template.detail_head_foot',
                    params: { id: mailHeaderFooter.id },
                });
            });
        },

        checkCanBeDeleted(mailHeaderFooter) {
            return !mailHeaderFooter.salesChannels.length;
        },

        onDelete(item) {
            this.$refs.listing.deleteId = null;

            if (!this.checkCanBeDeleted(item)) {
                this.showDeleteErrorNotification(item);
            }

            return this.mailHeaderFooterRepository.delete(item.id).then(() => {
                this.$refs.listing.resetSelection();
                this.$refs.listing.doSearch();
            });
        },

        getMailHeaderFooterCriteria(mailHeaderFooter) {
            const criteria = new Criteria(1, null);

            criteria.addFilter(Criteria.equalsAny('id', mailHeaderFooter));

            criteria.addAssociation('salesChannels');

            return criteria;
        },

        onMultipleDelete() {
            const selectedMailHeaderFooters = Object.values(this.$refs.listing.selection).map((currentProxy) => {
                return currentProxy.id;
            });

            this.mailHeaderFooterRepository
                .search(this.getMailHeaderFooterCriteria(selectedMailHeaderFooters))
                .then((response) => {
                    response.forEach((mailHeaderFooter) => {
                        if (!this.checkCanBeDeleted(mailHeaderFooter)) {
                            this.showDeleteErrorNotification(mailHeaderFooter);
                        }
                    });

                    this.$refs.listing.deleteItems();
                });
        },

        showDeleteErrorNotification(item) {
            return this.createNotificationError({
                message: this.$t('sw-mail-header-footer.list.messageDeleteError', { name: item.name }, 0),
            });
        },

        updateRecords(result) {
            this.mailHeaderFooters = result;
        },
    },
};
