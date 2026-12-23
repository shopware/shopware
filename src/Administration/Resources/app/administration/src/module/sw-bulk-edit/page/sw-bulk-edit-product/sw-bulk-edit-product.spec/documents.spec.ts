/**
 * @sw-package inventory
 */
import type { ComponentPublicInstance } from 'vue';
import createWrapper, { sent } from './create-wrapper';

const { EntityCollection } = Shopware.Data;

const germanId = 'de-DE-id' as typeof Shopware.Context.api.languageId;

const warranty = { id: 'document-1', mediaId: 'warranty', title: 'Warranty', position: 0, translated: {} };

describe('src/module/sw-bulk-edit/page/sw-bulk-edit-product documents', () => {
    afterEach(() => {
        Shopware.Store.get('context').api.languageId = Shopware.Context.api.systemLanguageId;
        jest.restoreAllMocks();
    });

    /** @characterization */
    it('saves the documents by file and also reaches variant copies when they are overwritten', async () => {
        Shopware.Store.get('swBulkEdit').selectedIds = ['product-1', 'product-2'];
        const wrapper = await createWrapper({ product: { documents: [warranty] } });
        await flushPromises();

        const documentsField = wrapper.find('.sw-bulk-edit-change-field-documents');
        expect(documentsField.text()).toContain('sw-bulk-edit.product.documents.changeSubLabel');

        await documentsField.find('.sw-bulk-edit-change-field__change input').setValue('checked');
        await wrapper.find('.sw-bulk-edit-product__save-action').trigger('click');
        await flushPromises();
        await wrapper.find('.footer-right button').trigger('click');
        await flushPromises();

        expect(sent.changes).toEqual([
            {
                field: 'documents',
                type: 'overwrite',
                value: [{ mediaId: 'warranty', title: 'Warranty', position: 0 }],
                mappingReferenceField: 'mediaId',
                includeVariantCopies: true,
                onlyCurrentLanguage: false,
                selectedIds: ['product-1', 'product-2'],
            },
        ]);
    });

    /** @characterization */
    it('does not save documents while one of them has no name', async () => {
        Shopware.Store.get('swBulkEdit').selectedIds = ['product-1'];
        const wrapper = await createWrapper({ product: { documents: [{ ...warranty, title: ' ' }] } });
        await flushPromises();

        await wrapper
            .find('.sw-bulk-edit-change-field-documents .sw-bulk-edit-change-field__change input')
            .setValue('checked');

        expect(wrapper.find('.sw-bulk-edit-product__save-action').attributes('disabled')).toBeDefined();
    });

    /** @characterization */
    it('does not count documents while no product is selected', async () => {
        Shopware.Store.get('swBulkEdit').selectedIds = [];
        const searchIds = jest.fn();
        await createWrapper({
            productRepository: { create: () => ({ isNew: () => true }), get: () => Promise.resolve({}), searchIds },
        });
        await flushPromises();

        expect(searchIds).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('only clears the current language while another language is edited, without the variant copies', async () => {
        Shopware.Store.get('swBulkEdit').selectedIds = ['product-1'];
        const wrapper = await createWrapper({ product: { documents: [warranty] } });
        await flushPromises();

        const documentsField = () => wrapper.find('.sw-bulk-edit-change-field-documents');
        const changeType = () => documentsField().find('.sw-bulk-edit-change-type__selection').attributes('value');
        await documentsField().find('.sw-bulk-edit-change-field__change input').setValue('checked');

        Shopware.Store.get('context').api.languageId = germanId;
        await flushPromises();
        expect(changeType()).toBe('clear');
        expect(documentsField().text()).not.toContain('sw-bulk-edit.product.documents.changeSubLabel');

        Shopware.Store.get('context').api.languageId = Shopware.Context.api.systemLanguageId;
        await flushPromises();
        expect(changeType()).toBe('overwrite');

        Shopware.Store.get('context').api.languageId = germanId;
        await flushPromises();

        const checkbox = documentsField().find('.sw-bulk-edit-change-field__change input');
        expect((checkbox.element as HTMLInputElement).checked).toBe(false);
        await checkbox.setValue('checked');
        await wrapper.find('.sw-bulk-edit-product__save-action').trigger('click');
        await flushPromises();
        await wrapper.find('.footer-right button').trigger('click');
        await flushPromises();

        expect(sent.changes).toEqual([
            expect.objectContaining({
                field: 'documents',
                type: 'clear',
                includeVariantCopies: false,
                onlyCurrentLanguage: true,
            }),
        ]);
    });

    /** @characterization */
    it('restores the inheritance of variants in another language instead of clearing only that language', async () => {
        Shopware.Store.get('swBulkEdit').selectedIds = ['variant-1'];
        const wrapper = await createWrapper({
            product: {
                documents: new EntityCollection('/product-document', 'product_document', Shopware.Context.api, null, [
                    warranty as unknown as Entity<'product_document'>,
                ]),
            },
            params: { parentId: 'parent_id', includesDigital: '0' },
        });
        await flushPromises();

        Shopware.Store.get('context').api.languageId = germanId;
        await flushPromises();

        await wrapper
            .find('.sw-bulk-edit-change-field-documents .sw-bulk-edit-change-field__change input')
            .setValue('checked');
        await wrapper.find('.sw-bulk-edit-product__save-action').trigger('click');
        await flushPromises();
        await wrapper.find('.footer-right button').trigger('click');
        await flushPromises();

        expect(sent.changes).toEqual([
            expect.objectContaining({ field: 'documents', type: 'clear', value: null, onlyCurrentLanguage: false }),
        ]);
    });

    /**
     * Saving with add selected restored the inheritance, which deleted the variants' own documents.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24275#issuecomment-7942586168
     */
    it('adds nothing to variants while their documents are inherited', async () => {
        Shopware.Store.get('swBulkEdit').selectedIds = ['variant-1'];
        const wrapper = await createWrapper({
            product: { documents: [warranty] },
            params: { parentId: 'parent_id', includesDigital: '0' },
        });
        await flushPromises();

        const documentsField = wrapper.find('.sw-bulk-edit-change-field-documents');
        await documentsField.find('.sw-bulk-edit-change-field__change input').setValue('checked');
        documentsField
            .findComponent<ComponentPublicInstance>('.sw-bulk-edit-change-type__selection')
            .vm.$emit('update:value', 'add');
        await flushPromises();

        await wrapper.find('.sw-bulk-edit-product__save-action').trigger('click');
        await flushPromises();
        await wrapper.find('.footer-right button').trigger('click');
        await flushPromises();

        expect(sent.changes).toEqual([expect.objectContaining({ field: 'documents', type: 'add', value: null })]);
    });

    /**
     * A variant that inherited the parent's documents showed only the added file afterwards.
     * @regression
     * @see https://github.com/shopware/shopware/pull/24275#issuecomment-7942586168
     */
    it('keeps the documents of the parent in every language when the inheritance of variants is removed', async () => {
        Shopware.Store.get('swBulkEdit').selectedIds = ['variant-1'];
        const german = { languageId: germanId, mediaId: 'garantie', title: 'Garantie' };
        const translations = [
            { languageId: Shopware.Context.api.languageId, mediaId: 'warranty', title: 'Warranty' },
            { id: 'translation-1', ...german },
        ];
        const wrapper = await createWrapper({
            product: {
                documents: new EntityCollection('/product-document', 'product_document', Shopware.Context.api, null, [
                    { ...warranty, translations } as unknown as Entity<'product_document'>,
                ]),
            },
            params: { parentId: 'parent_id', includesDigital: '0' },
        });
        await flushPromises();

        const documentsField = wrapper.find('.sw-bulk-edit-change-field-documents');
        await documentsField.find('.sw-bulk-edit-change-field__change input').setValue('checked');
        await documentsField.findComponent('sw-inheritance-switch-stub').trigger('inheritance-remove');
        documentsField
            .findComponent<ComponentPublicInstance>('.sw-bulk-edit-change-type__selection')
            .vm.$emit('update:value', 'add');
        await flushPromises();

        await wrapper.find('.sw-bulk-edit-product__save-action').trigger('click');
        await flushPromises();
        await wrapper.find('.footer-right button').trigger('click');
        await flushPromises();

        expect(sent.changes).toEqual([expect.objectContaining({ field: 'documents', type: 'add' })]);
        expect([...(sent.changes[0] as { value: object[] }).value]).toEqual([
            { mediaId: 'warranty', title: 'Warranty', position: 0, translations: [german] },
        ]);
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/pull/24275
     */
    it('unticks the language clear of variants before their parent is reloaded in the default language', async () => {
        Shopware.Store.get('swBulkEdit').selectedIds = ['variant-1'];
        const product = { documents: [warranty] };
        const productRepository = {
            create: () => ({ isNew: () => true, ...product }),
            get: jest.fn(() => Promise.resolve(product)),
            searchIds: () => Promise.resolve({ total: 1, data: ['variant-1'] }),
        };
        const wrapper = await createWrapper({ product, productRepository, params: { parentId: 'parent_id' } });
        await flushPromises();

        Shopware.Store.get('context').api.languageId = germanId;
        await flushPromises();
        const checkbox = () => wrapper.find('.sw-bulk-edit-change-field-documents .sw-bulk-edit-change-field__change input');
        await checkbox().setValue('checked');

        productRepository.get.mockReturnValue(new Promise(() => {}));
        Shopware.Store.get('context').api.languageId = Shopware.Context.api.systemLanguageId;
        await flushPromises();

        expect((checkbox().element as HTMLInputElement).checked).toBe(false);
    });

    /** @characterization */
    it('keeps the documents of variants inherited after they are loaded again in the default language', async () => {
        Shopware.Store.get('swBulkEdit').selectedIds = ['variant-1'];
        const wrapper = await createWrapper({
            product: {
                documents: new EntityCollection('/product-document', 'product_document', Shopware.Context.api, null, [
                    warranty as unknown as Entity<'product_document'>,
                ]),
            },
            params: { parentId: 'parent_id', includesDigital: '0' },
        });
        await flushPromises();

        const inheritanceSwitch = () => wrapper.find('.sw-bulk-edit-change-field-documents sw-inheritance-switch-stub');
        expect(inheritanceSwitch().attributes('is-inherited')).toBe('true');

        await wrapper
            .findComponent('.sw-bulk-edit-change-field-documents sw-inheritance-switch-stub')
            .trigger('inheritance-remove');
        await flushPromises();
        expect(inheritanceSwitch().attributes('is-inherited')).toBe('false');

        Shopware.Store.get('context').api.languageId = germanId;
        await flushPromises();
        Shopware.Store.get('context').api.languageId = Shopware.Context.api.systemLanguageId;
        await flushPromises();

        expect(inheritanceSwitch().attributes('is-inherited')).toBe('true');
    });
});
