/**
 * @sw-package inventory
 */

import './store';
import template from './sw-seo-url.html.twig';
import './sw-seo-url.scss';

const Criteria = Shopware.Data.Criteria;
const EntityCollection = Shopware.Data.EntityCollection;
const { Defaults } = Shopware;

/**
 * Sequences that are not URL-allowed inside a SEO path: a `%` that is not
 * part of a valid percent-escape, the fragment marker `#`, backslashes and
 * ASCII control characters. Query strings (`?`) and valid `%XX` escapes are
 * allowed. Keep this regex in sync with
 * `Shopware\\Core\\Content\\Seo\\Validation\\Constraint\\ValidSeoPathInfo::DISALLOWED_CHARACTERS_PATTERN`.
 */
// eslint-disable-next-line no-control-regex
const DISALLOWED_SEO_PATH_CHARS = /%(?![0-9A-Fa-f]{2})|[#\\\x00-\x1F\x7F]/;

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: [
        'repositoryFactory',
        'acl',
    ],

    emits: ['on-change-sales-channel'],

    mixins: [],

    props: {
        salesChannelId: {
            type: String,
            required: false,
            default: null,
        },

        urls: {
            type: Array,
            required: false,
            default() {
                return [];
            },
        },

        isLoading: {
            type: Boolean,
            required: false,
            default: false,
        },

        hasDefaultTemplate: {
            type: Boolean,
            required: false,
            default: true,
        },

        disabled: {
            type: Boolean,
            required: false,
            default: false,
        },

        resultLimit: {
            type: Number,
            required: false,
            default: 25,
        },
    },

    data() {
        return {
            currentSalesChannelId: this.salesChannelId,
            showEmptySeoUrlError: false,
        };
    },

    computed: {
        seoUrlCollection() {
            return Shopware.Store.get('swSeoUrl').seoUrlCollection;
        },

        currentSeoUrl() {
            if (!Shopware.Store.get('swSeoUrl')) {
                return {};
            }

            return Shopware.Store.get('swSeoUrl').currentSeoUrl;
        },

        defaultSeoUrl() {
            return Shopware.Store.get('swSeoUrl').defaultSeoUrl;
        },

        seoUrlRepository() {
            return this.repositoryFactory.create('seo_url');
        },

        salesChannelRepository() {
            return this.repositoryFactory.create('sales_channel');
        },

        isUnsupportedSalesChannel() {
            if (!Shopware.Store.get('swSeoUrl')) {
                return true;
            }

            if (Shopware.Store.get('swSeoUrl').salesChannelCollection === null) {
                return true;
            }

            const salesChannel = Shopware.Store.get('swSeoUrl').salesChannelCollection.find((entry) => {
                return entry.id === this.currentSalesChannelId;
            });

            // Product comparison and agentic commerce sales channels do not serve SEO URLs.
            const unsupportedTypeIds = [
                Defaults.productComparisonTypeId,
                // @deprecated tag:v6.8.0 - entry will be removed together with `Defaults.agenticCommerceTypeId`.
                Defaults.agenticCommerceTypeId,
            ];

            return this.currentSalesChannelId !== null && unsupportedTypeIds.includes(salesChannel?.typeId);
        },

        currentSalesChannel() {
            const salesChannelCollection = Shopware.Store.get('swSeoUrl')?.salesChannelCollection;

            return salesChannelCollection?.find((entry) => entry.id === this.currentSalesChannelId) ?? null;
        },

        currentSalesChannelIsHeadless() {
            return this.currentSalesChannel?.typeId === Defaults.apiSalesChannelTypeId;
        },

        canReadSalesChannelDomains() {
            return this.acl.can('sales_channel_domain:read');
        },

        /**
         * Without `sales_channel_domain:read` the domains are not loaded, so a missing
         * external storefront domain cannot be told apart from an unreadable one.
         */
        headlessExternalStorefrontMissing() {
            return (
                this.currentSalesChannelIsHeadless && this.canReadSalesChannelDomains && !this.headlessExternalStorefrontUrl
            );
        },

        headlessExternalStorefrontUrl() {
            const url = this.currentSalesChannel?.domains?.find(
                (domain) => domain.isExternalStorefront && domain.languageId === Shopware.Context.api.languageId,
            )?.url;

            if (!url || url.endsWith('/')) {
                return url ?? null;
            }

            return `${url}/`;
        },

        seoUrlHelptext() {
            if (this.isUnsupportedSalesChannel) {
                return this.$t('sw-seo-url.textSeoUrlsNotSupported');
            }

            if (this.headlessExternalStorefrontMissing) {
                return this.$t('sw-seo-url-template-card.general.textExternalStorefrontRequired');
            }

            return null;
        },

        seoPathInfoError() {
            const seoPathInfo = this.currentSeoUrl?.seoPathInfo;

            if (typeof seoPathInfo !== 'string' || seoPathInfo === '') {
                return null;
            }

            if (!DISALLOWED_SEO_PATH_CHARS.test(seoPathInfo)) {
                return null;
            }

            return {
                code: 'CONTENT__SEO_URL_INVALID_CHARACTERS',
                detail: this.$t('sw-seo-url.errorInvalidCharacters'),
            };
        },

        hasAdditionalSeoSlot() {
            return this.$slots.hasOwnProperty('seo-additional');
        },

        allowInput() {
            return (
                (this.hasDefaultTemplate || this.currentSalesChannelId !== null) && !this.headlessExternalStorefrontMissing
            );
        },
    },

    watch: {
        urls() {
            this.initSeoUrlCollection();
            this.refreshCurrentSeoUrl();
        },
    },

    created() {
        Shopware.Utils.EventBus.on('sw-product-detail-save-finish', this.clearDefaultSeoUrls);

        this.createdComponent();
    },

    beforeUnmount() {
        Shopware.Utils.EventBus.off('sw-product-detail-save-finish', this.clearDefaultSeoUrls);
    },

    methods: {
        createSalesChannelCriteria(limit) {
            const salesChannelCriteria = new Criteria(1, limit);
            salesChannelCriteria.addAssociation('type');

            if (this.canReadSalesChannelDomains) {
                salesChannelCriteria.addAssociation('domains');
            }

            return salesChannelCriteria;
        },

        createdComponent() {
            this.initSalesChannelCollection();
            this.initSeoUrlCollection();
            if (!this.showEmptySeoUrlError) {
                this.refreshCurrentSeoUrl();
            }
        },

        initSalesChannelCollection() {
            const salesChannelCriteria = this.createSalesChannelCriteria(this.resultLimit);

            this.salesChannelRepository.search(salesChannelCriteria).then((salesChannelCollection) => {
                Shopware.Store.get('swSeoUrl').salesChannelCollection = salesChannelCollection;

                return this.loadSalesChannel(this.currentSalesChannelId);
            });
        },

        /**
         * Only the first page of sales channels is loaded up front, so the selected one may be missing.
         */
        loadSalesChannel(salesChannelId) {
            const salesChannelCollection = Shopware.Store.get('swSeoUrl').salesChannelCollection;
            if (!salesChannelId || !salesChannelCollection || salesChannelCollection.has(salesChannelId)) {
                return Promise.resolve();
            }

            const salesChannelCriteria = this.createSalesChannelCriteria(1);
            salesChannelCriteria.setIds([salesChannelId]);

            return this.salesChannelRepository.search(salesChannelCriteria).then((result) => {
                const salesChannel = result.first();
                const collection = Shopware.Store.get('swSeoUrl').salesChannelCollection;

                if (salesChannel && collection && !collection.has(salesChannel.id)) {
                    collection.add(salesChannel);
                }
            });
        },

        initSeoUrlCollection() {
            this.showEmptySeoUrlError = false;
            const seoUrlCollection = new EntityCollection(
                this.seoUrlRepository.route,
                this.seoUrlRepository.schema.entity,
                Shopware.Context.api,
                new Criteria(1, this.resultLimit),
            );

            const defaultSeoUrlData = this.urls.find((entityData) => {
                return entityData.salesChannelId === null;
            });

            if (defaultSeoUrlData === undefined && (this.hasDefaultTemplate || this.urls.length <= 0)) {
                this.showEmptySeoUrlError = true;
            }

            const defaultSeoUrlEntity = this.seoUrlRepository.create();
            Object.assign(defaultSeoUrlEntity, defaultSeoUrlData);
            seoUrlCollection.add(defaultSeoUrlEntity);
            Shopware.Store.get('swSeoUrl').defaultSeoUrl = defaultSeoUrlEntity;

            this.urls.forEach((entityData) => {
                const entity = this.seoUrlRepository.create();
                Object.assign(entity, entityData);

                seoUrlCollection.add(entity);
            });

            if (!Shopware.Store.get('swSeoUrl').defaultSeoUrl) {
                this.showEmptySeoUrlError = true;
            }

            Shopware.Store.get('swSeoUrl').seoUrlCollection = seoUrlCollection;
            Shopware.Store.get('swSeoUrl').originalSeoUrls = this.urls;
            this.clearDefaultSeoUrls();
        },

        clearDefaultSeoUrls() {
            this.seoUrlCollection.forEach((entity) => {
                if (entity.id === this.defaultSeoUrl.id) {
                    return;
                }

                if (entity.seoPathInfo === this.defaultSeoUrl.seoPathInfo) {
                    entity.seoPathInfo = null;
                }
            });
        },

        refreshCurrentSeoUrl() {
            const actualLanguageId = Shopware.Context.api.languageId;

            const currentSeoUrl = this.seoUrlCollection.find((entity) => {
                return entity.languageId === actualLanguageId && entity.salesChannelId === this.currentSalesChannelId;
            });

            if (!currentSeoUrl) {
                const entity = this.seoUrlRepository.create();
                // Fetch any seo url as template, since we need to know foreignKey, pathInfo and the routeName
                const seoUrl =
                    this.seoUrlCollection.find((item) => {
                        return item.pathInfo && item.routeName && item.foreignKey;
                    }) || {};

                entity.foreignKey = this.defaultSeoUrl?.foreignKey ?? seoUrl.foreignKey;
                entity.isCanonical = true;
                entity.languageId = actualLanguageId;
                entity.salesChannelId = this.currentSalesChannelId;
                entity.routeName = this.defaultSeoUrl?.routeName ?? seoUrl.routeName;
                entity.pathInfo = this.defaultSeoUrl?.pathInfo ?? seoUrl.pathInfo;
                entity.isModified = true;

                this.seoUrlCollection.add(entity);

                Shopware.Store.get('swSeoUrl').currentSeoUrl = entity;

                return;
            }

            Shopware.Store.get('swSeoUrl').currentSeoUrl = currentSeoUrl;
        },

        onSalesChannelChanged(salesChannelId) {
            this.currentSalesChannelId = salesChannelId;
            this.loadSalesChannel(salesChannelId);
            this.$emit('on-change-sales-channel', salesChannelId);
            this.refreshCurrentSeoUrl();
        },
    },
};
