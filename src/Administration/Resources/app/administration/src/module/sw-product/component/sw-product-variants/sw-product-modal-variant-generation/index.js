/*
 * @sw-package inventory
 */

import template from './sw-product-modal-variant-generation.html.twig';
import VariantsGenerator from '../../../helper/sw-products-variants-generator';
import './sw-product-modal-variant-generation.scss';

const { Criteria } = Shopware.Data;
const { Mixin, Context } = Shopware;
const { md5 } = Shopware.Utils.format;

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    template,

    inject: [
        'feature',
        'repositoryFactory',
        'mediaService',
        'swProductDetailLoadAll',
    ],

    emits: ['modal-close', 'variations-finish-generate'],

    mixins: [Mixin.getByName('listing'), Mixin.getByName('notification')],

    props: {
        product: {
            type: Object,
            required: true,
        },

        groups: {
            type: Array,
            required: true,
        },

        selectedGroups: {
            type: Array,
            required: true,
        },

        actualStatus: {
            type: String,
            default: 'is-physical',
            required: false,
        },
    },

    data() {
        return {
            activeTab: 'options',
            isLoading: false,
            actualProgress: 0,
            maxProgress: 0,
            progressType: '',
            variantsNumber: 0,
            variantsGenerator: null,
            showUploadModal: false,
            variantGenerationQueue: { createQueue: [], deleteQueue: [], extendQueue: [] },
            term: '',
            paginatedVariantArray: [],
            disableRouteParams: true,
            downloadFilesForAllVariants: [],
            usageOfFiles: {},
            idToIndex: {},
            productDownloadFolderId: null,
            allowDigitalVariantsWithoutDownloads: false,
            isAddOnly: false,
            originalConfiguratorSettings: [],
        };
    },

    computed: {
        variantGenerationTabs() {
            const tabs = [
                {
                    label: this.$t('sw-product.variations.configuratorModal.selectOptions'),
                    name: 'options',
                },
            ];

            if (this.variantsNumber) {
                tabs.push(
                    {
                        label: this.$t('sw-product.variations.configuratorModal.priceSurcharges'),
                        name: 'prices',
                    },
                    {
                        label: this.$t('sw-product.variations.configuratorModal.defineRestrictions'),
                        name: 'restrictions',
                    },
                );
            }

            return tabs;
        },

        currencies() {
            return Shopware.Store.get('swProductDetail').currencies;
        },

        uploadCardDescription() {
            const snippetKey = this.allowDigitalVariantsWithoutDownloads
                ? 'sw-product.variations.configuratorModal.uploadCardExternalManagementDescription'
                : 'sw-product.variations.configuratorModal.uploadCardDescription';

            return this.$t(snippetKey);
        },

        productRepository() {
            return this.repositoryFactory.create('product');
        },

        optionRepository() {
            return this.repositoryFactory.create('property_group_option');
        },

        mediaRepository() {
            return this.repositoryFactory.create('media');
        },

        // @deprecated tag:v6.8.0 - Will be removed, no longer needed
        progressInPercentage() {
            Shopware.Feature.triggerDeprecationOrThrow(
                'V6_8_0_0',
                'sw-product-modal-variant-generation.progressInPercentage is deprecated. Will be removed, no longer needed.',
            );

            return this.actualProgress / (this.maxProgress * 100);
        },

        progressMessage() {
            if (this.progressType === 'delete') {
                return this.$t('sw-product.variations.progressTypeDeleted');
            }
            if (this.progressType === 'upsert') {
                return this.$t('sw-product.variations.progressTypeGenerated');
            }
            if (this.progressType === 'calc') {
                return this.$t('sw-product.variations.progressTypeCalculated');
            }
            return '';
        },

        buttonVariant() {
            if (this.variantsNumber <= 0) {
                return 'critical';
            }
            return 'primary';
        },

        buttonLabel() {
            if (this.variantsNumber <= 0) {
                return this.$t('sw-product.variations.deleteVariationsButton');
            }

            return this.$t('sw-product.variations.generateVariationsButton');
        },

        isGenerateButtonDisabled() {
            if (this.allowDigitalVariantsWithoutDownloads) {
                return false;
            }

            return this.variantGenerationQueue.createQueue.some((item) => {
                return item.downloads.length === 0 && item.type === 'digital';
            });
        },
    },

    watch: {
        variantGenerationQueue() {
            this.getList();
            this.showUploadModal = true;
        },

        isAddOnly() {
            if (this.isAddOnly) {
                this.emptyConfiguratorSettings();
                return;
            }

            this.addOriginalConfiguratorSettings();
        },
    },

    created() {
        this.createdComponent();
    },

    beforeUnmount() {
        this.beforeUnmountComponent();
    },

    methods: {
        createdComponent() {
            this.mediaService.getDefaultFolderId('product_download').then((folderId) => {
                this.productDownloadFolderId = folderId;
            });

            this.variantsGenerator = new VariantsGenerator();
            this.term = '';

            this.variantsGenerator.on('queues', this.onQueuesHandler);

            this.variantsGenerator.on('progress-max', this.onProgressMaxHandler);

            this.variantsGenerator.on('progress-actual', this.onProgressActualHandler);
        },

        beforeUnmountComponent() {
            if (this.variantsGenerator.off) {
                this.variantsGenerator.off('queues', this.onQueuesHandler);
                this.variantsGenerator.off('progress-max', this.onProgressMaxHandler);
                this.variantsGenerator.off('progress-actual', this.onProgressActualHandler);
            }
        },

        onQueuesHandler(queues) {
            const optionIdsToSearch = this.product.configuratorSettings.reduce((result, element) => {
                if (result.indexOf(element.option.id) < 0) {
                    result.push(element.option.id);
                }

                return result;
            }, []);

            if (optionIdsToSearch.length > 0) {
                const criteria = new Criteria(1, 500);
                criteria.addFilter(Criteria.equalsAny('id', optionIdsToSearch));
                criteria.addAssociation('group');

                this.optionRepository.search(criteria).then((options) => {
                    queues.createQueue.forEach((item, index) => {
                        item.options.forEach((option) => {
                            option.entity = options.get(option.id);
                        });

                        item.options.sort((firstOption, secondOption) => {
                            const firstGroupName = firstOption.entity.group.name;
                            const secondGroupName = secondOption.entity.group.name;

                            return firstGroupName.localeCompare(secondGroupName);
                        });

                        item.downloads = [];
                        if (!Shopware.Feature.isActive('v6.8.0.0')) {
                            item.productStates = [];
                        }
                        item.type = 'physical';
                        item.id = Shopware.Utils.createId();
                        this.idToIndex[item.id] = index;
                    });

                    this.variantGenerationQueue = queues;
                    this.total = queues.createQueue.length;
                });
            } else {
                this.variantGenerationQueue = queues;
                this.total = queues.createQueue.length;
            }
            this.isLoading = false;
        },

        onProgressMaxHandler(maxProgress) {
            this.maxProgress = maxProgress.progress;
            this.progressType = maxProgress.type;
        },

        onProgressActualHandler(actualProgress) {
            this.actualProgress = actualProgress.progress;
            this.progressType = actualProgress.type;
        },

        /**
         *
         * @param fileName string must include filename and its extension: "example.png"
         * @param variant
         */
        removeFile(fileName, variant) {
            // keep all downloadable files expect the one that should be removed
            variant.downloads = variant.downloads.filter(
                (download) => `${download.fileName}.${download.fileExtension}` !== fileName,
            );

            // check if file is used in another place
            this.usageOfFiles[fileName] = this.usageOfFiles[fileName].filter((id) => id !== variant.id);
            if (this.usageOfFiles[fileName].length === 0) {
                delete this.usageOfFiles[fileName];
            }
            const fileUsedElsewhere = this.usageOfFiles[fileName];

            if (!fileUsedElsewhere) {
                // removes file from the array, so it won't be shown inside the top upload component
                this.downloadFilesForAllVariants = this.downloadFilesForAllVariants.filter(
                    (download) => `${download.fileName}.${download.fileExtension}` !== fileName,
                );
            }
        },

        removeFileForAllVariants(file) {
            const fileName = `${file.fileName}.${file.fileExtension}`;
            const usage = this.usageOfFiles[fileName];

            if (usage) {
                usage.forEach((use) => {
                    const index = this.idToIndex[use];
                    const variant = this.variantGenerationQueue.createQueue[index];
                    variant.downloads = variant.downloads.filter(
                        (download) => `${download.fileName}.${download.fileExtension}` !== fileName,
                    );
                });
                delete this.usageOfFiles[fileName];
            }

            this.downloadFilesForAllVariants = this.downloadFilesForAllVariants.filter(
                (download) => download.id !== file.id,
            );
        },

        getList() {
            if (!this.variantGenerationQueue) {
                this.paginatedVariantArray = [];

                return;
            }

            const filteredQueue = [];
            this.variantGenerationQueue.createQueue.forEach((item) => {
                item.options.some((option) => {
                    const name = option.entity.translated?.name || option.entity.name;
                    if (name.toUpperCase().includes(this.term.toUpperCase()) || this.term === '') {
                        filteredQueue.push(item);
                        return true;
                    }

                    return false;
                });
            });

            const start = this.page * this.limit - this.limit;
            const end = start + this.limit;
            this.total = filteredQueue.length;
            this.paginatedVariantArray = filteredQueue.slice(start, end);
        },

        handlePageChange(opts) {
            this.onPageChange(opts);
            this.getList();
        },

        generateVariants() {
            this.isLoading = true;

            const queues = {
                deleteQueue: this.variantGenerationQueue.deleteQueue,
                extendQueue: this.variantGenerationQueue.extendQueue ?? [],
                createQueue: this.variantGenerationQueue.createQueue.map((item) => {
                    const variant = {
                        ...item,
                        options: item.options.map((option) => ({ id: option.id })),
                        downloads: item.downloads.map((download) => ({
                            id: md5(`${item.id}${download.id}`),
                            mediaId: download.id,
                        })),
                    };

                    if (variant.type === 'digital') {
                        variant.maxPurchase = 1;
                        variant.minPurchase = 1;
                        variant.isCloseout = false;
                        variant.shippingFree = false;
                    }

                    return variant;
                }),
            };

            const originalOptionIds = new Set(this.originalConfiguratorSettings.map((setting) => setting.optionId));
            const configuratorSettings = [
                ...this.originalConfiguratorSettings,
                ...this.product.configuratorSettings.filter((setting) => !originalOptionIds.has(setting.optionId)),
            ];

            const savedVariants = [...queues.extendQueue, ...queues.createQueue];

            this.variantsGenerator
                .saveVariantRestrictions()
                .then(() => this.variantsGenerator.saveVariantListingConfig())
                // Deleting variants removes the settings of all options without a variant, so the settings are saved after it.
                // They are saved before the new variants, so that they exist even when only a part of the variants is saved.
                .then(() => this.variantsGenerator.saveVariants({ ...queues, extendQueue: [], createQueue: [] }))
                .then(() => this.variantsGenerator.saveConfiguratorSettings(configuratorSettings, savedVariants))
                .then(() => this.variantsGenerator.saveVariants({ ...queues, deleteQueue: [] }))
                .then(() => {
                    this.$emit('variations-finish-generate');
                    this.$emit('modal-close');
                    this.isLoading = false;
                    this.actualProgress = 0;
                    this.maxProgress = 0;

                    this.swProductDetailLoadAll();
                })
                .catch((error) => {
                    this.isLoading = false;
                    this.actualProgress = 0;
                    this.maxProgress = 0;

                    const apiError = error?.response?.data?.errors?.[0];

                    this.createNotificationError({
                        message:
                            apiError?.code === 'CONTENT__DUPLICATE_PRODUCT_NUMBER'
                                ? this.$t('sw-product.notification.notificationSaveErrorProductNoAlreadyExists', {
                                      productNo: apiError.meta?.parameters?.number,
                                  })
                                : this.$t('sw-product.variations.generatedListMessageGenerateError'),
                    });
                });
        },

        showNextStep() {
            this.isLoading = true;
            this.variantsGenerator.generateVariants(this.currencies, this.product, this.isAddOnly);
            this.isLoading = false;
        },

        calcVariantsNumber() {
            // Group all option ids
            const groupedData = this.product.configuratorSettings.reduce((accumulator, element) => {
                const groupId = element.option.groupId;
                const grouped = accumulator[groupId];

                if (grouped) {
                    grouped.push(element.option.id);
                    return accumulator;
                }

                accumulator[groupId] = [element.option.id];
                return accumulator;
            }, {});

            // Get only the values
            const groupedDataValues = Object.values(groupedData);

            // Multiply each group options when options are selected
            this.variantsNumber =
                groupedDataValues.length > 0
                    ? groupedDataValues.map((group) => group.length).reduce((curr, length) => curr * length)
                    : 0;
        },

        onChangeAllVariantValues(checked) {
            let variants = this.variantGenerationQueue.createQueue;
            if (this.term) {
                variants = this.paginatedVariantArray;
            }

            if (!checked) {
                this.usageOfFiles = {};
                variants.forEach((item) => {
                    item.downloads = [];
                    if (!Shopware.Feature.isActive('v6.8.0.0')) {
                        item.productStates = [];
                    }
                    item.type = 'physical';
                });
                this.getList();

                return;
            }

            variants.forEach((item) => {
                item.downloads = [...this.downloadFilesForAllVariants];
                this.updateUsageForAllVariantFiles(item.id);

                if (!Shopware.Feature.isActive('v6.8.0.0')) {
                    item.productStates = ['is-download'];
                }
                item.type = 'digital';
            });

            this.getList();
        },

        onChangeVariantValue(checked, item) {
            if (!checked) {
                Object.keys(this.usageOfFiles).forEach((key) => {
                    this.usageOfFiles[key] = this.usageOfFiles[key].filter((id) => id !== item.id);
                    if (this.usageOfFiles[key].length === 0) {
                        delete this.usageOfFiles[key];
                        this.downloadFilesForAllVariants = this.downloadFilesForAllVariants.filter(
                            (download) => `${download.fileName}.${download.fileExtension}` !== key,
                        );
                    }
                });

                item.downloads = [];
                if (!Shopware.Feature.isActive('v6.8.0.0')) {
                    item.productStates = [];
                }
                item.type = 'physical';

                return;
            }

            item.downloads = [...this.downloadFilesForAllVariants];
            this.updateUsageForAllVariantFiles(item.id);

            if (!Shopware.Feature.isActive('v6.8.0.0')) {
                item.productStates = ['is-download'];
            }
            item.type = 'digital';
        },

        isUploadDisabled(item) {
            return item.downloads.length === 0;
        },

        isExistingMedia(files, targetId) {
            return files.some(({ id }) => {
                return id === targetId;
            });
        },

        successfulUpload(event, item) {
            this.mediaRepository.get(event.targetId, Context.api).then((media) => {
                if (item) {
                    if (this.isExistingMedia(item.downloads, event.targetId)) {
                        return;
                    }

                    item.downloads.push(media);
                    this.pushFileToUsageList(`${media.fileName}.${media.fileExtension}`, item.id);
                    return;
                }

                if (!this.isExistingMedia(this.downloadFilesForAllVariants, event.targetId)) {
                    this.downloadFilesForAllVariants.push(media);
                }

                let variants = this.variantGenerationQueue.createQueue;
                if (this.term) {
                    variants = this.paginatedVariantArray;
                }

                variants.forEach((currentItem) => {
                    if (currentItem.type === 'digital') {
                        if (this.isExistingMedia(currentItem.downloads, event.targetId)) {
                            return;
                        }

                        currentItem.downloads.push(media);

                        this.pushFileToUsageList(`${media.fileName}.${media.fileExtension}`, currentItem.id);
                    }
                });
            });
        },

        updateUsageForAllVariantFiles(id) {
            this.downloadFilesForAllVariants.forEach((download) => {
                this.pushFileToUsageList(`${download.fileName}.${download.fileExtension}`, id);
            });
        },

        pushFileToUsageList(fileName, id) {
            if (!this.usageOfFiles[fileName]) {
                this.usageOfFiles[fileName] = [];
            }
            this.usageOfFiles[fileName].push(id);
        },

        onModalCancel() {
            this.addOriginalConfiguratorSettings();
            this.$emit('modal-close');
        },

        addOriginalConfiguratorSettings() {
            this.removeDuplicateEntries();
            this.originalConfiguratorSettings.forEach((configSetting) => {
                this.product.configuratorSettings.add(configSetting);
            });
            this.originalConfiguratorSettings = [];
            this.calcVariantsNumber();
        },

        emptyConfiguratorSettings() {
            this.originalConfiguratorSettings = [];
            this.product.configuratorSettings.getIds().forEach((id) => {
                this.originalConfiguratorSettings.push(this.product.configuratorSettings.get(id));
                this.product.configuratorSettings.remove(id);
            });

            this.calcVariantsNumber();
        },

        onTermChange(term) {
            this.term = term;
            this.getList();
        },

        removeDuplicateEntries() {
            const that = this;
            this.product.configuratorSettings.getIds().forEach((configSettingId) => {
                const configSetting = that.product.configuratorSettings.get(configSettingId);

                if (
                    this.originalConfiguratorSettings.find((setting) => {
                        return setting.optionId === configSetting.optionId;
                    }) !== undefined
                ) {
                    that.product.configuratorSettings.remove(configSettingId);
                }
            });
        },
    },
};
