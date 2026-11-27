/**
 * @sw-package inventory
 */
import { getSavedDocumentValues, matchParentDocuments, placeRemovedDocuments } from './product-document.helper';

function createDocument(productId: string, title: string, mediaId: string) {
    const document = Shopware.Service('repositoryFactory').create('product_document').create();
    Object.assign(document, { productId, title, mediaId, translated: { title, mediaId } });
    return document;
}

function getTitles(documents: Entity<'product_document'>[]) {
    return documents.map(({ productId, translated }) => `${productId}:${translated?.title}`);
}

describe('src/module/sw-product/component/sw-product-document-form/product-document.helper', () => {
    describe('getSavedDocumentValues', () => {
        /**
         * Variant document copies were looked up by the unsaved title and file, so none matched.
         * @regression
         * @see https://github.com/shopware/shopware/pull/23269
         */
        it('ignores unsaved changes of a saved document', () => {
            const document = createDocument('product', 'Manual v2', 'new-media');
            Object.assign(document, { _isNew: false });
            Object.assign(document.getOrigin(), { translated: { title: 'Manual', mediaId: 'saved-media' } });

            expect(getSavedDocumentValues(document)).toEqual({ title: 'Manual', mediaId: 'saved-media' });
        });

        /** @characterization */
        it('uses the current values of a new document', () => {
            expect(getSavedDocumentValues(createDocument('product', 'Manual', 'media'))).toEqual({
                title: 'Manual',
                mediaId: 'media',
            });
        });
    });

    describe('placeRemovedDocuments', () => {
        const parentDocuments = ['manual', 'guide', 'warranty'].map((name) => createDocument('parent', name, name));
        const place = (documents: Entity<'product_document'>[]) =>
            placeRemovedDocuments(documents, parentDocuments, matchParentDocuments(parentDocuments, documents));

        /** @characterization */
        it('puts a removed first document before the copy of the next one', () => {
            const documents = [
                createDocument('variant', 'sheet', 'sheet'),
                createDocument('variant', 'guide', 'guide'),
                createDocument('variant', 'warranty', 'warranty'),
            ];

            expect(getTitles(place(documents))).toEqual([
                'variant:sheet',
                'parent:manual',
                'variant:guide',
                'variant:warranty',
            ]);
        });

        /** @characterization */
        it('keeps removed documents in the parent order and adds them at the end when nothing is before them', () => {
            const sheet = createDocument('variant', 'sheet', 'sheet');

            expect(getTitles(place([sheet]))).toEqual([
                'variant:sheet',
                'parent:manual',
                'parent:guide',
                'parent:warranty',
            ]);
            expect(getTitles(place([createDocument('variant', 'manual', 'manual')]))).toEqual([
                'variant:manual',
                'parent:guide',
                'parent:warranty',
            ]);
        });
    });
});
