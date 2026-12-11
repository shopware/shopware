/**
 * @sw-package inventory
 */
import type { VueWrapper } from '@vue/test-utils';
import type { ComponentPublicInstance } from 'vue';
import repositoryFactory from 'test/_setup/_mocks_/repositoryFactory.service.mock';
import ChangesetGenerator from 'src/core/data/changeset-generator.data';
import EntityFactory from 'src/core/data/entity-factory.data';
import {
    mockSnackbar,
    createProduct,
    cleanupWrappers,
    createWrapper,
    createMedia,
    getDocuments,
    clickButton,
    selectMedia,
    addPersistedDocument,
} from './helpers';

function addTranslation(document: Entity<'product_document'>, values: Record<string, unknown>) {
    const translation = new EntityFactory().create(
        'product_document_translation',
        null,
        Shopware.Context.api,
    ) as Entity<'product_document_translation'>;
    Object.assign(translation, values);
    document.translations.add(translation);
}

function getRow(wrapper: VueWrapper, name: string) {
    const row = wrapper.findAll('.document-row').find((item) => item.text().includes(name));
    if (!row) {
        throw new Error(`Row not found: ${name}`);
    }
    return row;
}

function getRowNames(wrapper: VueWrapper) {
    return wrapper
        .findAll('.document-row')
        .map((row) => `${row.get('.document-number').text()} ${row.get('.sw-product-document-form__cell-text').text()}`);
}

function getDocumentTitles() {
    return [...getDocuments()!].map(({ position, translated }) => `${position} ${translated?.title}`);
}

async function selectDocuments(wrapper: VueWrapper, documents: Entity<'product_document'>[]) {
    const grid = wrapper.getComponent<ComponentPublicInstance>({ ref: 'documentGrid' });
    await grid.setData({ hasSelection: true });
    grid.vm.$emit('select-item', Object.fromEntries(documents.map((document) => [document.id, document])));
    await flushPromises();
}

async function switchToGerman() {
    const language = repositoryFactory.create('language').create();
    Object.assign(language, { name: 'German' });
    Shopware.Context.api.languageId = language.id;
    Shopware.Store.get('context').api.language = language;
    await flushPromises();
}

async function removeDocument(wrapper: VueWrapper, name: string) {
    const actions = getRow(wrapper, name).findAll('sw-context-menu-item-stub');
    await actions[actions.length - 1].trigger('click');
    await flushPromises();
}

/**
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23487
 * @seeException The acceptance criteria in the issue description are the decision; the issue has no comments.
 */
describe('sw-product-document-form variant restore', () => {
    const originalLanguage = Shopware.Context.api.languageId;
    const originalContextLanguage = Shopware.Store.get('context').api.language;
    let parentDocuments: Entity<'product_document'>[];
    let variantDocuments: Entity<'product_document'>[];

    beforeEach(() => {
        mockSnackbar.mockClear();
        Object.assign(global, { activeAclRoles: ['product.editor'] });
        Shopware.Context.api.languageId = Shopware.Context.api.systemLanguageId;
        const store = Shopware.Store.get('swProductDetail');
        store.$reset();
        store.product = createProduct();
        store.parentProduct = createProduct();
        store.product.parentId = store.parentProduct.id;

        const media = ['manual', 'guide', 'warranty'].map((name) => createMedia(name));
        parentDocuments = media.map((item, index) => addPersistedDocument(store.parentProduct, item, index));
        variantDocuments = [
            addPersistedDocument(store.product, createMedia('variant-sheet'), 0),
            ...media.map((item, index) => addPersistedDocument(store.product, item, index + 1)),
        ];
    });

    afterEach(() => {
        Shopware.Context.api.languageId = originalLanguage;
        Shopware.Store.get('context').api.language = originalContextLanguage;
        cleanupWrappers();
    });

    /** @behavior */
    it('marks a removed parent document as Removed without asking first', async () => {
        const wrapper = await createWrapper();

        await removeDocument(wrapper, 'guide');

        expect(wrapper.find('.upload-modal').exists()).toBe(false);
        expect(getDocumentTitles()).toEqual([
            '0 variant-sheet',
            '1 manual',
            '2 warranty',
        ]);
        expect(getRowNames(wrapper)).toEqual([
            '1 variant-sheet',
            '2 manual',
            '– guide',
            '3 warranty',
        ]);
        const removedRow = getRow(wrapper, 'guide');
        expect(removedRow.get('.sw-product-document-form__removed-badge').text()).toBe(
            'sw-product.documentForm.removedForVariant',
        );
        expect(removedRow.findAll('.sw-product-document-form__cell--removed')).toHaveLength(2);
        expect(removedRow.get('.sw-product-document-form__restore-action').text()).toBe(
            'sw-product.documentForm.restoreForVariant',
        );
        expect(new ChangesetGenerator().generate(Shopware.Store.get('swProductDetail').product).deletionQueue).toEqual([
            expect.objectContaining({ entity: 'product_document', key: variantDocuments[2].id }),
        ]);
        expect(mockSnackbar).toHaveBeenCalledWith(
            expect.objectContaining({ variant: 'success', message: 'sw-product.documentForm.removeForVariantSuccess' }),
        );
    });

    /** @behavior */
    it('shows a parent document as Removed when the saved variant no longer has it', async () => {
        const store = Shopware.Store.get('swProductDetail');
        store.product.documents!.remove(variantDocuments[1].id);
        store.product.getOrigin().documents = Shopware.Data.EntityCollection.fromCollection(store.product.documents!);

        const wrapper = await createWrapper();

        expect(getRowNames(wrapper)).toEqual([
            '1 variant-sheet',
            '– manual',
            '2 guide',
            '3 warranty',
        ]);
    });

    /** @behavior */
    it('does not restore a document without permission to add documents', async () => {
        const store = Shopware.Store.get('swProductDetail');
        store.product.documents!.remove(variantDocuments[1].id);
        Object.assign(global, { activeAclRoles: ['product.viewer'] });
        const wrapper = await createWrapper();

        await getRow(wrapper, 'manual').get('.sw-product-document-form__restore-action').trigger('click');
        await flushPromises();

        expect(getDocuments()).toHaveLength(3);
        expect(mockSnackbar).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('recognises a copy that shares the parent file only in another language', async () => {
        const sharedMediaId = createMedia('manual-de').id;
        addTranslation(parentDocuments[0], { languageId: 'german', title: 'Handbuch', mediaId: sharedMediaId });
        addTranslation(variantDocuments[1], { languageId: 'german', title: 'Handbuch', mediaId: sharedMediaId });
        variantDocuments[1].translated = { ...variantDocuments[1].translated, mediaId: createMedia('manual-v2').id };

        const wrapper = await createWrapper();

        expect(getRowNames(wrapper)).toEqual([
            '1 variant-sheet',
            '2 manual',
            '3 guide',
            '4 warranty',
        ]);
        expect(wrapper.findAll('.sw-product-document-form__variant-badge')).toHaveLength(1);
        expect(getRow(wrapper, 'variant-sheet').find('.sw-product-document-form__variant-badge').exists()).toBe(true);
    });

    /** @behavior */
    it('marks a copy as Variant only right after its file is replaced', async () => {
        addTranslation(variantDocuments[1], {
            languageId: Shopware.Context.api.systemLanguageId,
            title: 'manual',
            mediaId: parentDocuments[0].mediaId,
            _isNew: false,
        });
        const wrapper = await createWrapper();

        await getRow(wrapper, 'manual').findAll('sw-context-menu-item-stub')[0].trigger('click');
        await flushPromises();
        await selectMedia(wrapper, [createMedia('manual-v2')]);
        await clickButton(wrapper, 'global.default.apply');
        await flushPromises();

        expect(getRowNames(wrapper)).toEqual([
            '1 variant-sheet',
            '2 manual',
            '– manual',
            '3 guide',
            '4 warranty',
        ]);
        expect(wrapper.findAll('.document-row')[1].find('.sw-product-document-form__variant-badge').exists()).toBe(true);
    });

    /** @behavior */
    it('drops a variant-only document from the list when it is removed', async () => {
        const wrapper = await createWrapper();

        await removeDocument(wrapper, 'variant-sheet');

        expect(getRowNames(wrapper)).toEqual([
            '1 manual',
            '2 guide',
            '3 warranty',
        ]);
        expect(wrapper.find('.sw-product-document-form__removed-badge').exists()).toBe(false);
    });

    /** @behavior */
    it('puts a restored document back at its old position', async () => {
        const wrapper = await createWrapper();
        await removeDocument(wrapper, 'guide');
        mockSnackbar.mockClear();

        await getRow(wrapper, 'guide').get('.sw-product-document-form__restore-action').trigger('click');
        await flushPromises();

        expect(getDocumentTitles()).toEqual([
            '0 variant-sheet',
            '1 manual',
            '2 guide',
            '3 warranty',
        ]);
        const restored = getDocuments()![2];
        expect(restored.id).not.toBe(parentDocuments[1].id);
        expect(restored).toMatchObject({
            productId: Shopware.Store.get('swProductDetail').product.id,
            mediaId: parentDocuments[1].mediaId,
            title: 'guide',
        });
        expect(wrapper.find('.sw-product-document-form__removed-badge').exists()).toBe(false);
        expect(mockSnackbar).toHaveBeenCalledWith(
            expect.objectContaining({ variant: 'success', message: 'sw-product.documentForm.restoreForVariantSuccess' }),
        );
    });

    /** @behavior */
    it('keeps a Removed row in place when the document above it moves down', async () => {
        const wrapper = await createWrapper();
        await removeDocument(wrapper, 'guide');

        await getRow(wrapper, 'manual').get('[aria-label="sw-product.documentForm.contextMoveDown"]').trigger('click');
        await flushPromises();

        expect(getRowNames(wrapper)).toEqual([
            '1 variant-sheet',
            '2 warranty',
            '– guide',
            '3 manual',
        ]);
    });

    /** @behavior */
    it('restores several selected documents at once', async () => {
        const wrapper = await createWrapper();
        await removeDocument(wrapper, 'manual');
        await removeDocument(wrapper, 'warranty');
        mockSnackbar.mockClear();

        await selectDocuments(wrapper, [parentDocuments[0], variantDocuments[2], parentDocuments[2]]);
        await wrapper.get('.sw-product-document-form__bulk-restore').trigger('click');
        await flushPromises();

        expect(getDocumentTitles()).toEqual([
            '0 variant-sheet',
            '1 manual',
            '2 guide',
            '3 warranty',
        ]);
        expect(mockSnackbar).toHaveBeenCalledTimes(1);
        expect(mockSnackbar).toHaveBeenCalledWith(
            expect.objectContaining({
                variant: 'success',
                message: 'sw-product.documentForm.restoreForVariantSuccess',
            }),
        );
    });

    /** @behavior */
    it('skips Removed rows when removing a mixed selection', async () => {
        const wrapper = await createWrapper();
        await removeDocument(wrapper, 'guide');

        await selectDocuments(wrapper, [parentDocuments[1], variantDocuments[3], variantDocuments[1]]);
        await wrapper.get('.mt-link--critical').trigger('click');
        await flushPromises();

        expect(wrapper.find('.upload-modal').exists()).toBe(false);
        expect(getDocumentTitles()).toEqual(['0 variant-sheet']);
        expect(mockSnackbar).toHaveBeenLastCalledWith(
            expect.objectContaining({ message: 'sw-product.documentForm.removeForVariantSuccess' }),
        );
    });

    /** @behavior */
    it('does not offer restore in another language and asks before removing a translation there', async () => {
        const wrapper = await createWrapper();
        await removeDocument(wrapper, 'guide');
        await switchToGerman();

        expect(getRow(wrapper, 'guide').get('.sw-product-document-form__restore-action').attributes('disabled')).toBe(
            'true',
        );

        await removeDocument(wrapper, 'manual');

        expect(wrapper.get('.upload-modal').attributes('title')).toBe('sw-product.documentForm.removeLanguageVersionTitle');
        expect(getDocuments()).toHaveLength(3);
    });

    /** @characterization */
    it('asks before removing every document of a variant', async () => {
        const wrapper = await createWrapper();

        await selectDocuments(wrapper, variantDocuments);
        await wrapper.get('.mt-link--critical').trigger('click');
        await flushPromises();

        expect(wrapper.get('.upload-modal').attributes('title')).toBe('sw-product.documentForm.bulkRemoveTitle');
        expect(getDocuments()).toHaveLength(4);

        await wrapper.get('.sw-product-document-form__confirm-remove').trigger('click');
        await flushPromises();

        expect(getDocuments()).toHaveLength(0);
        expect(mockSnackbar).toHaveBeenLastCalledWith(
            expect.objectContaining({ message: 'sw-product.documentForm.bulkRemoveSuccess' }),
        );
    });
});
