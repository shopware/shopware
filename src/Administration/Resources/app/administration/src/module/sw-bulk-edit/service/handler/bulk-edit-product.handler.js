import BulkEditBaseHandler from './bulk-edit-base.handler';
import RetryHelper from '../../../../core/helper/retry.helper';

const types = Shopware.Utils.types;
const { Service, Application } = Shopware;
const { Criteria } = Shopware.Data;
const { cloneDeep } = Shopware.Utils.object;

/**
 * @class
 * @extends BulkEditBaseHandler
 * @sw-package inventory
 */
class BulkEditProductHandler extends BulkEditBaseHandler {
    constructor() {
        super();
        this.name = 'bulkEditProductHandler';
        this.calculatePriceService = Application.getContainer('factory').apiService.getByName('calculate-price');
        this.entityName = 'product';
        this.entityIds = [];
        this.products = {};
    }

    async bulkEdit(entityIds, payload, context) {
        this.entityIds = entityIds;
        const taxId = payload.find((change) => change.field === 'taxId')?.value;
        const price = payload.find((change) => change.field === 'price')?.value;
        const purchasePrices = payload.find((change) => change.field === 'purchasePrices')?.value;
        let updatedPricePayload = [];

        if (taxId || price || purchasePrices) {
            await this.getProducts();
        }

        if (this.shouldRecalculateTax(taxId, price, purchasePrices)) {
            updatedPricePayload = await this.recalculatePrices(taxId, price, purchasePrices);

            payload = payload.filter((change) => change.field !== 'taxId');
        }

        if (price || purchasePrices) {
            updatedPricePayload = this.updatePriceDirectly(price, purchasePrices, updatedPricePayload);

            payload = payload.filter((change) => change.field !== 'price' && change.field !== 'purchasePrices');
        }

        const syncPayload = await this.buildBulkSyncPayload(payload);

        if (updatedPricePayload.length) {
            if (!types.isEmpty(syncPayload) && 'upsert-product' in syncPayload) {
                syncPayload['upsert-product'].payload = this.mapProductPricesToSyncPayload(
                    syncPayload['upsert-product'].payload,
                    updatedPricePayload,
                );
            } else {
                syncPayload['upsert-product'] = {
                    action: 'upsert',
                    entity: 'product',
                    payload: updatedPricePayload,
                };
            }
        }

        if (types.isEmpty(syncPayload)) {
            return Promise.resolve({ data: [] });
        }

        return RetryHelper.retry(() => {
            return this.syncService.sync(
                syncPayload,
                {},
                {
                    'single-operation': 1,
                    'sw-language-id': Shopware.Context.api.languageId,
                    ...context,
                },
            );
        });
    }

    shouldRecalculateTax(taxId, price, purchasePrices) {
        return taxId && this.isNullPrice(price, purchasePrices);
    }

    isNullPrice(price, purchasePrices) {
        return !price || !price[0].listPrice || !price[0].regulationPrice || !purchasePrices;
    }

    mapProductPricesToSyncPayload(syncPayload, updatePricePayload) {
        const mappedPayload = [];
        syncPayload.forEach((payload) => {
            const pricePayload = updatePricePayload.find((productPrice) => productPrice.id === payload.id);

            if (pricePayload) {
                payload = { ...payload, ...pricePayload };
                updatePricePayload = updatePricePayload.filter((productPrice) => productPrice.id !== payload.id);
            }

            mappedPayload.push(payload);
        });

        return mappedPayload.concat(updatePricePayload);
    }

    getProducts() {
        const productRepository = Service('repositoryFactory').create('product');

        const criteria = new Criteria(1, 25);
        criteria.setIds(this.entityIds);

        return productRepository.search(criteria, Shopware.Context.api).then((products) => {
            this.products = products;
        });
    }

    async recalculatePrices(taxId, inputPrice, inputPurchasePrices) {
        const updatePriceTax = {};
        const updateListPriceTax = {};
        const updateRegulationPriceTax = {};
        const updatePurchasePriceTax = {};

        const products = this.products.filter((product) => product.taxId !== taxId);

        products.forEach((product) => {
            if (!inputPrice) {
                const productPrice = product.price
                    ?.filter((price) => price.linked)
                    ?.map((price) => this.getRecalculatePrice(price));

                if (!types.isEmpty(productPrice)) {
                    updatePriceTax[product.id] = productPrice;
                }
            }

            if (!inputPrice || !inputPrice[0].listPrice) {
                const productListPrice = product.price
                    ?.filter((price) => price.listPrice?.linked)
                    ?.map((price) => this.getRecalculatePrice(price.listPrice));

                if (!types.isEmpty(productListPrice)) {
                    updateListPriceTax[product.id] = productListPrice;
                }
            }

            if (!inputPrice || !inputPrice[0].regulationPrice) {
                const productRegulationPrice = product.price
                    ?.filter((price) => price.regulationPrice?.linked)
                    ?.map((price) => this.getRecalculatePrice(price.regulationPrice));

                if (!types.isEmpty(productRegulationPrice)) {
                    updateRegulationPriceTax[product.id] = productRegulationPrice;
                }
            }

            if (!inputPurchasePrices) {
                const productPurchasePrice = product.purchasePrices
                    ?.filter((price) => price.linked)
                    ?.map((price) => this.getRecalculatePrice(price));

                if (!types.isEmpty(productPurchasePrice)) {
                    updatePurchasePriceTax[product.id] = productPurchasePrice;
                }
            }
        });

        const results = await Promise.all([
            this.calculatePrices(taxId, updatePriceTax),
            this.calculatePrices(taxId, updateListPriceTax),
            this.calculatePrices(taxId, updateRegulationPriceTax),
            this.calculatePrices(taxId, updatePurchasePriceTax),
        ]);

        const calculatedPrices = results[0];
        const calculatedListPrices = results[1];
        const calculatedRegulationPrices = results[2];
        const calculatedPurchasePrices = results[3];
        const reformatted = [];

        products.forEach((product) => {
            const calculatedPrice = calculatedPrices[product.id] ?? [];
            const calculatedListPrice = calculatedListPrices[product.id] ?? [];
            const calculatedRegulationPrice = calculatedRegulationPrices[product.id] ?? [];
            const calculatedPurchasePrice = calculatedPurchasePrices[product.id] ?? [];
            const currentPrice = {
                id: product.id,
                taxId: taxId,
            };

            if (product.price) {
                currentPrice.price = this.getCalculatedPrices(
                    product.price,
                    calculatedPrice,
                    calculatedListPrice,
                    calculatedRegulationPrice,
                );
            }

            if (product.purchasePrices) {
                currentPrice.purchasePrices = this.getCalculatedPrices(product.purchasePrices, calculatedPurchasePrice);
            }

            reformatted.push(currentPrice);
        });

        return reformatted;
    }

    getRecalculatePrice(price) {
        return {
            price: price.gross,
            currencyId: price.currencyId,
        };
    }

    async calculatePrices(taxId, prices) {
        if (prices === null || Object.keys(prices).length === 0) {
            return {};
        }

        return this.calculatePriceService.calculatePrices(taxId, prices);
    }

    getCalculatedPrices(dbPrices, calculatedPrices, calculatedListPrices = [], calculatedRegulationPrices = []) {
        const price = [];
        dbPrices.forEach((dbPrice) => {
            const { currencyId, listPrice, regulationPrice } = dbPrice;
            if (dbPrice.linked && calculatedPrices[currencyId]) {
                dbPrice.net = dbPrice.gross - this.getTax(calculatedPrices[currencyId].calculatedTaxes);
            }

            if (listPrice?.linked && calculatedListPrices[currencyId]) {
                dbPrice.listPrice.net = listPrice.gross - this.getTax(calculatedListPrices[currencyId].calculatedTaxes);
            }

            if (regulationPrice?.linked && calculatedRegulationPrices[currencyId]) {
                const regulationPriceTaxes = calculatedRegulationPrices[currencyId].calculatedTaxes;
                dbPrice.regulationPrice.net = regulationPrice.gross - this.getTax(regulationPriceTaxes);
            }

            price.push(dbPrice);
        });

        return price;
    }

    getTax(calculatedTaxes) {
        let tax = 0;

        calculatedTaxes.forEach((item) => {
            tax += item.tax;
        });

        return tax;
    }

    updatePriceDirectly(inputPrice, inputPurchasePrices, calculatedProductPrices) {
        const payload = [];
        this.products.forEach((product) => {
            const calculatedPrice = calculatedProductPrices.find((productPrice) => productPrice.id === product.id);
            const currentData = calculatedPrice ?? { id: product.id };

            if (inputPrice) {
                const originalPrice = calculatedPrice?.price ?? product.price;
                currentData.price = this.updatePrice(inputPrice[0], originalPrice);
            }

            if (inputPurchasePrices) {
                currentData.purchasePrices = this.updatePrice(inputPurchasePrices[0], product.purchasePrices);
            }

            if (calculatedPrice) {
                calculatedProductPrices = calculatedProductPrices.filter((productPrice) => productPrice.id !== product.id);
            }

            payload.push(currentData);
        });

        return payload.concat(calculatedProductPrices);
    }

    updatePrice(inputPrice, dbPrices) {
        const currencyId = inputPrice.currencyId;
        let productPrices = [];
        const dbPrice = dbPrices?.find((productPrice) => productPrice.currencyId === currencyId) ?? null;
        const currentPrice = this.getPrice(inputPrice, dbPrice);

        if (dbPrices) {
            productPrices = dbPrices.filter((productPrice) => productPrice.currencyId !== currencyId);
        }

        productPrices.push(currentPrice);

        return productPrices;
    }

    getPrice(inputPrice, dbPrice) {
        const dbListPrice = dbPrice?.listPrice;
        const dbRegulationPrice = dbPrice?.regulationPrice;
        let currentPrice = cloneDeep(inputPrice);
        currentPrice = this.formatPrice(currentPrice, dbPrice);

        // Set listPrice as the input value if exist, otherwise, set listPrice as the old value in the DB
        if (currentPrice.listPrice) {
            currentPrice.listPrice = this.formatPrice(currentPrice.listPrice, dbListPrice);
        } else if (dbListPrice) {
            currentPrice.listPrice = dbListPrice;
        }

        // Set regulationPrice as the input value if exist, otherwise, set regulationPrice as the old value in the DB
        if (currentPrice.regulationPrice) {
            currentPrice.regulationPrice = this.formatPrice(currentPrice.regulationPrice, dbRegulationPrice);
        } else if (dbRegulationPrice) {
            currentPrice.regulationPrice = dbRegulationPrice;
        }

        return currentPrice;
    }

    formatPrice(price, dbPrice) {
        const preserveFromDb = price.gross === null && price.net === null;

        if (price.gross === null) {
            price.linked = false;
            price.gross = dbPrice?.gross ?? 0;
        }

        if (price.net === null) {
            price.linked = false;
            price.net = dbPrice?.net ?? 0;
        }

        // When both gross and net were null (e.g. listPrice/regulationPrice-only bulk edit),
        // preserve base price semantics (linked) from DB to avoid unintended changes
        if (preserveFromDb && dbPrice?.linked !== undefined) {
            price.linked = dbPrice.linked;
        }

        return price;
    }

    /**
     * @private
     *
     * Bulk-adding media or documents must append each item after the product's own existing ones, so the position is
     * computed per product as the highest existing position + 1, instead of sharing a single value across all
     * selected products. Using the highest existing position (not the count) keeps it collision-free even when
     * a product's positions are non-contiguous, e.g. images at positions 1 and 3 get the new image at 4.
     */
    _getOneToManyRecordDecorator(change, existAssociations) {
        if (!['product_media', 'product_document'].includes(change.referenceEntity) || change.type !== 'add') {
            return null;
        }

        const nextPositionByEntity = {};
        this.entityIds.forEach((entityId) => {
            nextPositionByEntity[entityId] =
                this._maxAssociationPosition(existAssociations, change.referenceKey, entityId) + 1;
        });

        return (record, entityId) => {
            record.position = nextPositionByEntity[entityId];
            nextPositionByEntity[entityId] += 1;
        };
    }

    /**
     * @private
     *
     * Documents are written with their translations, so copies of the parent's documents keep the other languages.
     */
    _getEditableProperties(entity) {
        const properties = super._getEditableProperties(entity);

        return entity === 'product_document' ? [...properties, 'translations'] : properties;
    }

    /**
     * @private
     *
     * A document the product already has keeps its own translations.
     */
    _getOneToManyChange(updatePayload, localKey, mappingReferenceField, existedRecord = null) {
        if (existedRecord) {
            delete updatePayload.translations;
        }

        return super._getOneToManyChange(updatePayload, localKey, mappingReferenceField, existedRecord);
    }

    /**
     * @private
     *
     * Highest media or document position currently stored for a product, derived from the prefetched associations.
     * Returns -1 when the product has no media or documents yet, so the first appended one starts at position 0.
     */
    _maxAssociationPosition(existAssociations, referenceKey, entityId) {
        let maxPosition = -1;

        Object.values(existAssociations).forEach((associations) => {
            associations.forEach((association) => {
                if (association[referenceKey] !== entityId) {
                    return;
                }

                const position = Number.isFinite(association.position) ? association.position : 0;

                if (position > maxPosition) {
                    maxPosition = position;
                }
            });
        });

        return maxPosition;
    }

    /**
     * @private
     *
     * Overwrite and clear can also reach variants that removed the document inheritance.
     * The variant data is fetched before the parents' change is built, so a failed fetch drops the whole change
     * instead of applying it to the parents only.
     * Copies are matched by name in the admin's current language, like the sync writes them, so the page only
     * sends overwrite and add in the default language. Clear in another language only touches that language,
     * unless it restores the inheritance.
     */
    async _handleAssociationChange(fieldDefinition, change, isOneToOne = false) {
        if (fieldDefinition.entity !== 'product_document') {
            await super._handleAssociationChange(fieldDefinition, change, isOneToOne);
            return;
        }

        if (change.type === 'clear' && change.onlyCurrentLanguage) {
            await this._clearDocumentTranslations(Shopware.Context.api.languageId);
            return;
        }

        if (!change.includeVariantCopies || !['overwrite', 'clear'].includes(change.type)) {
            await super._handleAssociationChange(fieldDefinition, change, isOneToOne);
            return;
        }

        // The save sends the selection in chunks, so the variants selected in other chunks are excluded too.
        const selectedIds = change.selectedIds ?? this.entityIds;
        const variants = await this._fetchVariantsWithDocuments(selectedIds);
        const parentDocuments = await this._fetchParentDocuments(variants);
        await super._handleAssociationChange(fieldDefinition, change, isOneToOne);
        this._handleVariantDocumentCopies(change, parentDocuments, variants);
    }

    /**
     * @private
     *
     * Clear in another language removes only that language's name and file of the documents,
     * so they show the ones of the language they fall back to. The documents themselves stay.
     * Documents whose name and file in that language are already empty are left out.
     * The change is queued once every page is read, so a failed read leaves the documents untouched.
     */
    async _clearDocumentTranslations(languageId) {
        const documents = await this._fetchDocumentTranslations(languageId);
        const cleared = documents
            .filter(({ translations }) => translations.some(({ title, mediaId }) => title !== null || mediaId !== null))
            .map(({ id }) => ({ id, title: null, mediaId: null }));

        // An empty list would still reach the sync API, which rejects it.
        if (cleared.length) {
            this.groupedPayload.upsert.product_document ??= {};
            (this.groupedPayload.upsert.product_document.translations ??= []).push(...cleared);
        }
    }

    /**
     * @private
     *
     * Loads every page of the edited products' documents that have a name or file in the given language,
     * with only that language's values.
     */
    async _fetchDocumentTranslations(languageId, page = 1, documents = []) {
        const criteria = new Criteria(page, 500);
        criteria.addFilter(Criteria.equalsAny('productId', this.entityIds));
        criteria.addFilter(Criteria.equals('translations.languageId', languageId));
        criteria.getAssociation('translations').addFilter(Criteria.equals('languageId', languageId));
        criteria.addIncludes({
            product_document: ['id', 'translations'],
            product_document_translation: ['title', 'mediaId'],
        });

        const result = await this.repositoryFactory.create('product_document').search(criteria);
        documents.push(...result);

        if (result.total > documents.length) {
            return this._fetchDocumentTranslations(languageId, page + 1, documents);
        }

        return documents;
    }

    /**
     * @private
     *
     * Whether variants of the given products hold copies of their parent's documents,
     * which is when the variant option of the documents card makes a difference.
     * Stops at the first page of variant documents that holds a copy.
     */
    async hasVariantDocumentCopies(productIds, page = 1, loaded = 0) {
        const documents = await this._searchVariantDocuments(productIds, productIds, page);
        const variants = this._groupDocumentsByVariant(documents);
        const parentDocuments = await this._fetchParentDocuments(variants);

        if (variants.some((variant) => this._findDocumentCopies(variant, parentDocuments).length > 0)) {
            return true;
        }

        if (documents.total > loaded + documents.length) {
            return this.hasVariantDocumentCopies(productIds, page + 1, loaded + documents.length);
        }

        return false;
    }

    /**
     * @private
     *
     * The documents of the given variants' parents, grouped by parent, with only the values copies are matched by.
     * Variants without own documents are already left out, so most selections need no request here.
     */
    async _fetchParentDocuments(variants, page = 1, parentDocuments = {}, loaded = 0) {
        const parentIds = [...new Set(variants.map(({ parentId }) => parentId))];
        if (!parentIds.length) {
            return parentDocuments;
        }

        const criteria = new Criteria(page, 500);
        criteria.addFilter(Criteria.equalsAny('productId', parentIds));
        criteria.addFields('productId', 'mediaId', 'title');

        const result = await this.repositoryFactory.create('product_document').search(criteria);
        result.forEach((document) => {
            (parentDocuments[document.productId] ??= []).push(document);
        });

        if (result.total > loaded + result.length) {
            return this._fetchParentDocuments(variants, page + 1, parentDocuments, loaded + result.length);
        }

        return parentDocuments;
    }

    /**
     * @private
     *
     * Loads every page of the variants' own documents, grouped by variant.
     */
    async _fetchVariantsWithDocuments(selectedIds, page = 1, documents = []) {
        const result = await this._searchVariantDocuments(this.entityIds, selectedIds, page);
        documents.push(...result);

        if (result.total > documents.length) {
            return this._fetchVariantsWithDocuments(selectedIds, page + 1, documents);
        }

        return this._groupDocumentsByVariant(documents);
    }

    /**
     * @private
     *
     * One page of the own documents of the variants a bulk edit of their parents can reach:
     * - children of the given parents,
     * - that are not selected themselves, as those are handled like any other edited product.
     * Inheriting variants hold no rows, so they are left out by themselves.
     */
    _searchVariantDocuments(parentIds, selectedIds, page) {
        const criteria = new Criteria(page, 500);
        criteria.addFilter(Criteria.equalsAny('product.parentId', parentIds));
        criteria.addFilter(Criteria.not('AND', [Criteria.equalsAny('productId', selectedIds)]));
        criteria.addFields('productId', 'mediaId', 'title', 'position', 'product.parentId');

        return this.repositoryFactory.create('product_document').search(criteria);
    }

    /**
     * @private
     *
     * Groups the variants' documents into one entry per variant, with its id, parent and documents.
     */
    _groupDocumentsByVariant(documents) {
        const variants = new Map();
        documents.forEach((document) => {
            if (!variants.has(document.productId)) {
                variants.set(document.productId, {
                    id: document.productId,
                    parentId: document.product.parentId,
                    documents: [],
                });
            }

            variants.get(document.productId).documents.push(document);
        });

        return [...variants.values()];
    }

    /**
     * @private
     *
     * A variant's copies of its parent's documents: the documents with the same file and name.
     */
    _findDocumentCopies(variant, parentDocuments) {
        const documentKey = ({ mediaId, title }) => `${mediaId}.${title}`;
        const parentKeys = new Set((parentDocuments[variant.parentId] ?? []).map(documentKey));

        return variant.documents.filter((document) => parentKeys.has(documentKey(document)));
    }

    /**
     * @private
     *
     * Handles the variants' copies of their parent's documents (same file and name).
     * Clear removes them. Overwrite keeps the copies whose file is still in the new list and updates their name,
     * removes the others and adds the new files after the documents the variant keeps.
     * Documents only the variant has stay as they are, even when the new list holds the same file under
     * another name: the variant chose that name, and its file is not added a second time.
     */
    _handleVariantDocumentCopies(change, parentDocuments, variants) {
        const newDocuments = change.type === 'overwrite' ? change.value : [];
        const newTitleByMediaId = new Map(newDocuments.map(({ mediaId, title }) => [mediaId, title]));

        variants.forEach((variant) => {
            const copies = this._findDocumentCopies(variant, parentDocuments);
            if (!copies.length) {
                return;
            }

            // A copy whose file is gone from the new list is removed, one whose file stays is renamed if needed.
            const removed = copies.filter(({ mediaId }) => !newTitleByMediaId.has(mediaId));
            const renamed = copies.filter(
                ({ mediaId, title }) => newTitleByMediaId.has(mediaId) && newTitleByMediaId.get(mediaId) !== title,
            );

            // The new files the variant does not have yet go after the documents it keeps.
            const kept = variant.documents.filter((document) => !removed.includes(document));
            const added = newDocuments.filter(({ mediaId }) => !kept.some((document) => document.mediaId === mediaId));
            let position = Math.max(-1, ...kept.map((document) => document.position ?? 0)) + 1;

            const key = `variant.${variant.id}`;
            const upserts = [
                ...renamed.map(({ id, mediaId }) => ({ id, title: newTitleByMediaId.get(mediaId) })),
                ...added.map(({ mediaId, title }) => ({ productId: variant.id, mediaId, title, position: position++ })),
            ];

            if (removed.length) {
                this.groupedPayload.delete.product_document[key] = removed.map(({ id }) => ({ id }));
            }

            if (upserts.length) {
                this.groupedPayload.upsert.product_document[key] = upserts;
            }
        });
    }
}

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default BulkEditProductHandler;
