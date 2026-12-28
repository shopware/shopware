/*
 * @sw-package inventory
 */

import EventEmitter from 'events';
import ChangesetGenerator from '../../../core/data/changeset-generator.data';
import RetryHelper from '../../../core/helper/retry.helper';

const { deepCopyObject, hasOwnProperty } = Shopware.Utils.object;
const { md5 } = Shopware.Utils.format;

const SYNC_HEADERS = { 'indexing-behavior': 'use-queue-indexing' };

const RESTRICTIONS_SYNC_HEADERS = { 'indexing-behavior': 'disable-indexing' };

const CHUNK_SIZE = 100;

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default class VariantsGenerator extends EventEmitter {
    constructor() {
        super();

        this.product = null;

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement
         */
        this.productIds = [];

        // set dependencies
        this.syncService = Shopware.Service('syncService');

        /**
         * @deprecated tag:v6.8.0 - Will be removed without replacement
         */
        this.cacheService = Shopware.Service('cacheApiService');
        this.httpClient = this.syncService.httpClient;

        // local data
        this.languageId = null;
        this.changesetGenerator = new ChangesetGenerator();
    }

    /**
     * Saves configurator settings using the sync API directly.
     * This approach avoids issues with stale entity origin state that could cause
     * DELETE requests for settings already cascade-deleted on the server.
     * Only upserts are performed, no deletions.
     *
     * @param {EntityCollection} configuratorSettings - The configurator settings to save
     * @param {Array} createQueue - Queue of variants to be created or extended (used to determine truly new options)
     * @returns {Promise}
     */
    saveConfiguratorSettings(configuratorSettings, createQueue = []) {
        if (!configuratorSettings || configuratorSettings.length === 0) {
            return Promise.resolve();
        }

        const newOptionIds = new Set();
        createQueue.forEach((variant) => {
            if (variant.options) {
                variant.options.forEach((option) => {
                    newOptionIds.add(option.id);
                });
            }
        });

        const payload = configuratorSettings
            .filter((setting) => {
                if (!setting.isNew()) {
                    return true;
                }

                return newOptionIds.has(setting.optionId);
            })
            .map((setting) => ({
                id: setting.id,
                productId: this.product.id,
                optionId: setting.optionId,
                mediaId: setting.mediaId,
                price: setting.price,
                position: setting.position ?? 0,
                customFields: setting.customFields,
            }));

        if (payload.length === 0) {
            return Promise.resolve();
        }

        return this.syncService.sync(
            [
                {
                    entity: 'product_configurator_setting',
                    action: 'upsert',
                    payload,
                },
            ],
            {},
            SYNC_HEADERS,
        );
    }

    saveVariantRestrictions() {
        const variantRestrictions = this.product?.variantRestrictions;

        if (!this.product?.id || variantRestrictions === undefined || !this.hasVariantRestrictionsChanges()) {
            return Promise.resolve();
        }

        const payload = [
            {
                id: this.product.id,
                variantRestrictions: variantRestrictions === null ? null : deepCopyObject(variantRestrictions),
            },
        ];

        return this.syncService.sync(
            [
                {
                    entity: 'product',
                    action: 'upsert',
                    payload,
                },
            ],
            {},
            // No indexer reads the variant restrictions, they only decide which variants get generated.
            // Indexing this write would re-index the parent and all its variants for nothing.
            RESTRICTIONS_SYNC_HEADERS,
        );
    }

    hasVariantRestrictionsChanges() {
        const { changes } = this.changesetGenerator.generate(this.product);

        return changes !== null && hasOwnProperty(changes, 'variantRestrictions');
    }

    /**
     * Saves the variant listing config of the parent product.
     * Required because `generateVariants` applies a default config for completely new variant products,
     * which would otherwise be dropped when the product detail page reloads after the generation.
     *
     * @returns {Promise}
     */
    saveVariantListingConfig() {
        const variantListingConfig = this.product?.variantListingConfig;

        if (!this.product?.id || !variantListingConfig || !this.hasVariantListingConfigChanges()) {
            return Promise.resolve();
        }

        const payload = [
            {
                id: this.product.id,
                variantListingConfig: deepCopyObject(variantListingConfig),
            },
        ];

        return this.syncService.sync(
            [
                {
                    entity: 'product',
                    action: 'upsert',
                    payload,
                },
            ],
            {},
            SYNC_HEADERS,
        );
    }

    hasVariantListingConfigChanges() {
        const { changes } = this.changesetGenerator.generate(this.product);

        return changes !== null && hasOwnProperty(changes, 'variantListingConfig');
    }

    /**
     * Saves the variants to the database via sync api.
     */
    saveVariants(queues) {
        return new Promise((resolveDelete, rejectDelete) => {
            // notify view to refresh progress
            this.emit('progress-max', {
                type: 'delete',
                progress: queues.deleteQueue.length,
            });

            // create mapping for api call
            const mapped = queues.deleteQueue.map((id) => {
                return { id };
            });

            // send api calls for delete
            this.processQueue('delete', mapped, 0, CHUNK_SIZE, resolveDelete, rejectDelete);
        }).then(() => {
            const upsertQueue = [...(queues.extendQueue ?? []), ...queues.createQueue];

            // notify view to refresh progress
            this.emit('progress-max', {
                type: 'upsert',
                progress: upsertQueue.length,
            });

            return new Promise((resolve, reject) => {
                // send api calls for extend and create
                this.processQueue('upsert', upsertQueue, 0, CHUNK_SIZE, resolve, reject);
            });
        });
    }

    generateVariants(currencies, product, isAddOnly = false) {
        this.product = product;
        const configuratorSettings = this.product.configuratorSettings;

        // This check is done to set a default value for completely new generated variants
        // without changing existing configuration
        if (
            !this.product.variantListingConfig ||
            (typeof this.product.variantListingConfig.displayParent !== 'boolean' &&
                !this.product.variantListingConfig.configuratorGroupConfig &&
                !this.product.variantListingConfig.mainVariantId)
        ) {
            this.product.variantListingConfig = {};
            this.product.variantListingConfig.displayParent = true;
        }

        return new Promise(() => {
            const grouped = this.groupTheOptions(configuratorSettings);

            // When nothing is selected
            if (grouped.length <= 0) {
                this.loadExisting(this.product.id).then((variantsOnServer) => {
                    const deleteArray = Object.keys(variantsOnServer).map((id) => {
                        return id;
                    });
                    this.emit('queues', {
                        createQueue: [],
                        deleteQueue: isAddOnly ? [] : deleteArray,
                        extendQueue: [],
                    });
                });
                return;
            }

            // create permutations of variants
            const permutations = this.buildCombinations(grouped);

            this.loadExisting(this.product.id)
                .then((variantsOnServer) => {
                    // filter deletable and creatable variations
                    return this.filterVariations(permutations, variantsOnServer, currencies, isAddOnly);
                })
                .then((queues) => {
                    this.emit('queues', queues);
                });
        });
    }

    filterVariations(newVariations, variationOnServer, currencies, isAddOnly = false) {
        const configuratorSettings = this.product.configuratorSettings;

        return new Promise((resolve) => {
            const createQueue = [];

            /*
             * {
             *      hash1: variantId
             *      hash2: variantId2
             *      hash3: variantId..
             * }
             *
             */
            const hashed = {};
            const numbers = {};
            const numberMap = {};

            for (const [key, variant] of Object.entries(variationOnServer)) {
                const hash = md5(JSON.stringify(variant.options.sort()));
                hashed[hash] = key;
                numberMap[hash] = variant.productNumber;
                numbers[variant.productNumber] = true;
            }

            let deleteQueue = [];
            if (!isAddOnly) {
                // Copy the hashed list with the sorted variations on the server.
                deleteQueue = deepCopyObject(hashed);
            }

            const newVariationsSorted = newVariations.map((variation) => variation.sort());

            // Get price changes for all option ids
            const priceChanges = configuratorSettings.reduce((result, element) => {
                result.push({
                    id: element.option.id,
                    price: element.price,
                });

                return result;
            }, []);

            // notify page that the generation starts now
            this.emit('progress-max', {
                type: 'calc',
                progress: newVariationsSorted.length,
            });

            let increment = 1;
            const validRestrictions = this.getValidRestrictions();

            // Check if the new variation exists on the server.
            newVariationsSorted.forEach((variation) => {
                if (this.isVariationRestricted(variation, validRestrictions)) {
                    return;
                }

                const hash = md5(JSON.stringify(variation));
                const exist = hashed[hash];

                /*
                When the variation exists on the server and in the user selection,
                then remove it from the delete queue. Otherwise create a new variation
                 */
                if (exist !== undefined) {
                    delete deleteQueue[hash];
                }
            });

            const { extendQueue, claimedVariations } = this.extendExistingVariants(
                deleteQueue,
                variationOnServer,
                newVariationsSorted.filter((variation) => {
                    return (
                        !this.isVariationRestricted(variation, validRestrictions) &&
                        hashed[md5(JSON.stringify(variation))] === undefined
                    );
                }),
            );

            Object.keys(deleteQueue).forEach((hash) => {
                delete numbers[numberMap[hash]];
            });

            // Check if the new variation exists on the server.
            newVariationsSorted.forEach((variation) => {
                if (claimedVariations.has(variation) || this.isVariationRestricted(variation, validRestrictions)) {
                    return;
                }

                const hash = md5(JSON.stringify(variation));
                const exist = hashed[hash];

                // handled in above loop
                if (exist !== undefined) {
                    return;
                }

                const variations = variation.map((optionId) => {
                    return { id: optionId };
                });

                // new variation price
                let variationPrice = {};

                // Go through each option and add price changes to main price of variation
                variations
                    .map((variationObject) => variationObject.id)
                    .forEach((variationId) => {
                        priceChanges.forEach((option) => {
                            if (!option.price) {
                                return;
                            }

                            if (option.id !== variationId) {
                                return;
                            }

                            // iterate through each currency
                            option.price.forEach((price) => {
                                const currencyId = price.currencyId;

                                let refCurrencyPrice;

                                if (variationPrice[currencyId]) {
                                    refCurrencyPrice = variationPrice[currencyId];
                                } else {
                                    // get parent price for currency
                                    refCurrencyPrice = this.product.price.find((productPrice) => {
                                        return productPrice.currencyId === price.currencyId;
                                    });
                                }

                                let refPrice = refCurrencyPrice;

                                // use the default price as fallback when no custom price for the currency exists
                                if (!refCurrencyPrice) {
                                    const defaultCurrency = currencies.find((currency) => {
                                        return currency.isSystemDefault;
                                    });

                                    const defaultCurrencyPrice = this.product.price.find((productPrice) => {
                                        return productPrice.currencyId === defaultCurrency.id;
                                    });

                                    const actualCurrency = currencies.find((currency) => {
                                        return currency.id === price.currencyId;
                                    });

                                    // recalculate price for currency with conversion factor
                                    refPrice = {
                                        net: defaultCurrencyPrice.net * actualCurrency.factor,
                                        gross: defaultCurrencyPrice.gross * actualCurrency.factor,
                                    };
                                }

                                // calculate new price with surcharge
                                const grossPrice = refPrice.gross + price.gross;
                                const netPrice = refPrice.net + price.net;

                                // push new currency price with surcharges to variation price
                                variationPrice[currencyId] = {
                                    currencyId: price.currencyId,
                                    gross: grossPrice,
                                    linked: price.linked,
                                    net: netPrice,
                                };
                            });
                        });
                    });

                // get generated number and increment
                const generated = this.createNumber(this.product.productNumber, increment, numbers);
                increment = generated.increment;

                // create new variant product
                const variantObject = {
                    parentId: this.product.id,
                    options: variations,
                    stock: 0,
                    productNumber: generated.number,
                };

                variationPrice = Object.values(variationPrice);

                // when variant has custom price then add it to price
                if (variationPrice.length > 0) {
                    variantObject.price = variationPrice;
                }

                // Add to create list
                createQueue.push(variantObject);
            });

            // create an array with only the values
            deleteQueue = Object.values(deleteQueue);

            // filter the create queue with the new restrictions
            const filteredCreateQueue = this.filterRestrictions(createQueue);

            // return the delete, create and extend queue
            resolve({ deleteQueue, createQueue: filteredCreateQueue, extendQueue });
        });
    }

    /**
     * Keeps variants that only lack options of newly added property groups. Each one takes over the first free
     * new variation that contains all its options and is removed from the given delete queue.
     *
     * @private
     */
    extendExistingVariants(deleteQueue, variationOnServer, missingVariations) {
        const extendQueue = [];
        const claimedVariations = new Set();

        // Variants with more options fit fewer variations, so they choose first
        const candidates = Object.entries(deleteQueue).sort(([, firstId], [, secondId]) => {
            return variationOnServer[secondId].options.length - variationOnServer[firstId].options.length;
        });

        candidates.forEach(([hash, id]) => {
            const { options } = variationOnServer[id];
            const match = missingVariations.find((variation) => {
                return !claimedVariations.has(variation) && options.every((optionId) => variation.includes(optionId));
            });

            if (!match) {
                return;
            }

            claimedVariations.add(match);
            // Contains the existing options as well, so that their missing configurator settings get saved
            extendQueue.push({ id, options: match.map((optionId) => ({ id: optionId })) });
            delete deleteQueue[hash];
        });

        return { extendQueue, claimedVariations };
    }

    createNumber(prefix, increment, numbers) {
        let exists = true;
        let number = null;

        // check for the first unused number
        while (exists) {
            number = `${prefix}.${increment}`;
            exists = numbers.hasOwnProperty(number);
            increment += 1;
        }

        return { number, increment };
    }

    getValidRestrictions() {
        if (!Array.isArray(this.product.variantRestrictions)) {
            return [];
        }

        return this.product.variantRestrictions.filter((restriction) => {
            return (
                restriction &&
                Array.isArray(restriction.values) &&
                restriction.values.length > 0 &&
                restriction.values.every((value) => Array.isArray(value.options) && value.options.length > 0)
            );
        });
    }

    isVariationRestricted(variations, validRestrictions = this.getValidRestrictions()) {
        if (validRestrictions.length === 0) {
            return false;
        }

        return validRestrictions.some((restriction) => {
            return restriction.values.reduce((exists, restrictionValue) => {
                const restrictionExist = restrictionValue.options.find((optionId) => {
                    const idOfOption = optionId.optionId ? optionId.optionId : optionId;

                    return variations.indexOf(idOfOption) >= 0;
                });

                return restrictionExist ? exists : false;
            }, true);
        });
    }

    filterRestrictions(createQueue) {
        const validRestrictions = this.getValidRestrictions();

        if (validRestrictions.length === 0) {
            return createQueue;
        }

        /**
         * Go through the whole createQueue and check for each variation,
         * if the option combination matches one of the restrictions
         */
        return createQueue.filter((newVariation) => {
            const variations = newVariation.options.map((variation) => variation.id);

            return !this.isVariationRestricted(variations, validRestrictions);
        });
    }

    loadExisting(id) {
        // Return all existing variations from the server
        return this.httpClient
            .get(`/_action/product/${id}/combinations`, {
                headers: this.syncService.getBasicHeaders(),
            })
            .then((response) => {
                return response.data;
            });
    }

    groupTheOptions(configurators) {
        // get all selected group id with the selected options
        //
        // {
        //     groupId: [optionId, optionId, ...],
        //     groupId: [optionId, optionId, ...],
        //     ...
        // }

        const groupedData = configurators.reduce((accumulator, configurator) => {
            const groupId = configurator.option.groupId;
            const grouped = accumulator[groupId];

            if (grouped) {
                grouped.push(configurator.option.id);
                return accumulator;
            }

            accumulator[groupId] = [configurator.option.id];

            return accumulator;
        }, {});

        // Return only the grouped options
        return Object.values(groupedData);
    }

    buildCombinations(data, group = [], value = null, index = 0) {
        // Recursion which build the permutation of all options (sorted in groups)
        const all = [];

        if (value !== null) {
            group.push(value);
        }

        if (index >= data.length) {
            all.push(group);
            return all;
        }

        data[index].forEach((entryValue) => {
            const nested = this.buildCombinations(data, group.slice(), entryValue, index + 1);

            nested.forEach((nestedItem) => {
                all.push(nestedItem);
            });
        });

        return all;
    }

    processQueue(type, queue, offset, limit, resolve, reject) {
        // Create a chunk
        const chunk = queue.slice(offset, offset + limit);
        if (chunk.length <= 0) {
            resolve();
            return;
        }

        // Emit the progress to the view
        this.emit('progress-actual', { type: type, progress: offset });

        const payload = [
            {
                action: type,
                entity: 'product',
                payload: chunk,
            },
        ];

        RetryHelper.retry(() => {
            return this.syncService.sync(payload, {}, SYNC_HEADERS);
        })
            .then(() => {
                this.processQueue(type, queue, offset + limit, limit, resolve, reject);
            })
            .catch(reject);
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed without replacement, the sync requests of the generator already queue
     * the indexing of the products they write
     */
    indexProducts(productIds) {
        Shopware.Feature.triggerDeprecationOrThrow(
            'V6_8_0_0',
            'VariantsGenerator.indexProducts() is deprecated. Will be removed without replacement.',
        );

        if (productIds.length <= 0) {
            return;
        }

        this.cacheService.indexProducts(productIds);
    }
}
