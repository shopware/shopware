/**
 * @sw-package inventory
 */
import { mount } from '@vue/test-utils';
import type { ComponentPublicInstance } from 'vue';
import repositoryFactory from 'test/_setup/_mocks_/repositoryFactory.service.mock';

const mockSnackbar = jest.fn<void, [{ message: string }]>();

jest.mock('src/app/composables/use-snackbar', () => ({
    __esModule: true,
    default: () => ({ addSnackbar: mockSnackbar, removeSnackbar: jest.fn() }),
}));

function createMedia(fileName: string, fileExtension = 'pdf') {
    const media = repositoryFactory.create('media').create();
    Object.assign(media, { fileName, fileExtension, fileSize: 1024 });
    return media;
}

const uploadSettings = {
    allowedExtensions: ['pdf'],
    allowedMimeTypesByExtension: { pdf: ['application/pdf'] },
    maxFileSize: 2048,
};

async function createWrapper(
    props: Record<string, unknown> = {},
    getUploadSettings = jest.fn().mockResolvedValue(uploadSettings),
) {
    return mount(await wrapTestComponent('sw-bulk-edit-product-documents', { sync: true }), {
        props,
        global: {
            provide: {
                repositoryFactory,
                productDocumentApiService: { getUploadSettings },
                mediaDefaultFolderService: { getDefaultFolderId: jest.fn().mockResolvedValue(null) },
            },
            stubs: {
                'mt-banner': { template: '<div class="mt-banner"><slot /></div>' },
                'mt-modal-root': { template: '<div><slot /></div>' },
                'mt-modal': { template: '<div><slot /><slot name="footer" /></div>' },
                'sw-upload-listener': true,
                'sw-media-upload-v2': true,
                'sw-media-modal-v2': true,
            },
        },
    });
}

async function selectMedia(wrapper: Awaited<ReturnType<typeof createWrapper>>, media: Entity<'media'>[]) {
    await wrapper.get('.sw-bulk-edit-product-documents__add').trigger('click');
    wrapper.getComponent<ComponentPublicInstance>('sw-media-upload-v2-stub').vm.$emit('media-upload-sidebar-open');
    await flushPromises();
    wrapper.getComponent<ComponentPublicInstance>('sw-media-modal-v2-stub').vm.$emit('media-modal-selection-change', media);
    await flushPromises();
}

describe('sw-bulk-edit-product-documents', () => {
    beforeEach(() => {
        mockSnackbar.mockClear();
        const product = repositoryFactory.create('product').create();
        Shopware.Store.get('swProductDetail').product = Object.assign(product, { states: [] as string[] });
    });

    afterEach(() => {
        Shopware.Store.get('context').api.languageId = Shopware.Context.api.systemLanguageId;
    });

    /** @characterization */
    it('explains each change type and only lists files when they are added or replace the documents', async () => {
        const add = await createWrapper({ changeType: 'add', productsWithDocumentsCount: 2 });
        expect(add.text()).toContain('sw-bulk-edit.product.documents.hintAdd');
        expect(add.find('.mt-banner').exists()).toBe(false);
        expect(add.find('.sw-bulk-edit-product-documents__add').exists()).toBe(true);

        const overwrite = await createWrapper({ changeType: 'overwrite', productsWithDocumentsCount: 2 });
        expect(overwrite.text()).toContain('sw-bulk-edit.product.documents.hintOverwrite');
        expect(overwrite.get('.mt-banner').text()).toBe('sw-bulk-edit.product.documents.bannerOverwrite');

        const clear = await createWrapper({ changeType: 'clear', productsWithDocumentsCount: 2 });
        expect(clear.find('.sw-bulk-edit-product-documents__hint').exists()).toBe(false);
        expect(clear.get('.mt-banner').text()).toBe('sw-bulk-edit.product.documents.bannerClear');
        expect(clear.find('.sw-bulk-edit-product-documents__add').exists()).toBe(false);
    });

    /** @characterization */
    it('tells that variants show the parent documents again after clearing', async () => {
        const wrapper = await createWrapper({ changeType: 'clear', isVariant: true });

        expect(wrapper.get('.mt-banner').text()).toBe('sw-bulk-edit.product.documents.bannerClearVariants');
    });

    /** @characterization */
    it('explains in another language that clearing only removes its names and files', async () => {
        Shopware.Store.get('context').api.languageId = 'de-DE-id' as typeof Shopware.Context.api.languageId;
        const wrapper = await createWrapper({ changeType: 'clear', isVariant: true });

        expect(wrapper.get('.mt-banner').text()).toBe('sw-bulk-edit.product.documents.bannerClearLanguage');

        const inherited = await createWrapper({ changeType: 'clear', isVariant: true, isInherited: true });
        expect(inherited.get('.mt-banner').text()).toBe('sw-bulk-edit.product.documents.bannerClearVariants');

        Shopware.Store.get('context').api.languageId = Shopware.Context.api.systemLanguageId;
        await flushPromises();

        expect(wrapper.get('.mt-banner').text()).toBe('sw-bulk-edit.product.documents.bannerClearVariants');
    });

    /**
     * @regression
     * @see https://github.com/shopware/shopware/pull/24275#issuecomment-7977818580
     */
    it('shows the file details of documents taken from the parent', async () => {
        const document = repositoryFactory.create('product_document').create();
        Object.assign(document, {
            title: 'Manual',
            mediaId: 'manual',
            translations: [
                { mediaId: 'anleitung', media: createMedia('anleitung') },
                { mediaId: 'manual', media: createMedia('manual') },
            ],
        });
        Shopware.Store.get('swProductDetail').product.documents!.add(document);
        const wrapper = await createWrapper();

        expect(wrapper.get('.sw-bulk-edit-product-documents__file-info').text()).toBe('manual.pdf · PDF · 1.00KB');
    });

    /** @characterization */
    it('lists selected files with an editable name and file details, and removes one', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        await selectMedia(wrapper, [createMedia('manual'), createMedia('warranty-card')]);

        const files = wrapper.findAll('.sw-bulk-edit-product-documents__file');
        expect(files.map((file) => file.get('input').element.value)).toEqual(['manual', 'warranty-card']);
        expect(files[0].get('input').attributes('aria-label')).toBe('sw-product.documentForm.columnTitle');
        expect(files[1].get('.sw-bulk-edit-product-documents__file-info').text()).toBe('warranty-card.pdf · PDF · 1.00KB');

        await files[0].get('.sw-bulk-edit-product-documents__remove').trigger('click');

        const documents = Shopware.Store.get('swProductDetail').product.documents!;
        expect([...documents].map(({ title, position }) => `${position} ${title}`)).toEqual(['0 warranty-card']);
    });

    /** @characterization */
    it('adds a file after the highest position and flags a blank name', async () => {
        const wrapper = await createWrapper();
        await flushPromises();
        const documents = Shopware.Store.get('swProductDetail').product.documents!;
        const inherited = repositoryFactory.create('product_document').create();
        Object.assign(inherited, { mediaId: 'inherited', title: 'Inherited', position: 4 });
        documents.add(inherited);

        await selectMedia(wrapper, [createMedia('manual')]);
        expect([...documents].map(({ position }) => position)).toEqual([4, 5]);

        await wrapper.findAll('.sw-bulk-edit-product-documents__file')[1].get('input').setValue(' ');
        expect(wrapper.text()).toContain('sw-product.documentForm.errorNameRequired');
    });

    /** @characterization */
    it('rejects a file that is already listed or that the upload settings do not allow', async () => {
        const wrapper = await createWrapper();
        await flushPromises();
        const manual = createMedia('manual');

        await selectMedia(wrapper, [manual]);
        const tooLarge = Object.assign(createMedia('catalog'), { fileSize: 2049 });
        await selectMedia(wrapper, [manual, createMedia('photo', 'png'), tooLarge]);

        expect(wrapper.findAll('.sw-bulk-edit-product-documents__file')).toHaveLength(1);
        expect(mockSnackbar.mock.calls.map(([{ message }]) => message)).toEqual([
            'sw-product.documentForm.errorDocumentDuplicated',
            'sw-product.documentForm.uploadHint',
            'sw-product.documentForm.uploadHint',
        ]);
    });

    /** @characterization */
    it('accepts any file type and hides the upload hint when the upload settings cannot be loaded', async () => {
        const wrapper = await createWrapper({}, jest.fn().mockRejectedValue(new Error('Request failed')));
        await flushPromises();

        await wrapper.get('.sw-bulk-edit-product-documents__add').trigger('click');
        expect(wrapper.find('.sw-bulk-edit-product-documents__upload-hint').exists()).toBe(false);

        await selectMedia(wrapper, [createMedia('archive', 'zip')]);
        expect(wrapper.findAll('.sw-bulk-edit-product-documents__file')).toHaveLength(1);
    });

    /** @characterization */
    it('offers the variant option only when variants hold copies and files are not just added', async () => {
        const noCopies = await createWrapper({ changeType: 'clear', applyToVariantCopies: true });
        expect(noCopies.find('.sw-bulk-edit-product-documents__variants').exists()).toBe(false);

        const add = await createWrapper({ changeType: 'add', hasVariantCopies: true, applyToVariantCopies: true });
        expect(add.find('.sw-bulk-edit-product-documents__variants').exists()).toBe(false);

        const overwrite = await createWrapper({ changeType: 'overwrite', hasVariantCopies: true });
        expect(overwrite.get('.sw-bulk-edit-product-documents__variants').text()).toContain(
            'sw-product.documentForm.applyToVariants',
        );

        const wrapper = await createWrapper({ changeType: 'clear', hasVariantCopies: true, applyToVariantCopies: true });
        expect(wrapper.get('.sw-bulk-edit-product-documents__variants').text()).toContain(
            'sw-product.documentForm.removeFromVariants',
        );
        await wrapper.get('.sw-bulk-edit-product-documents__variants input').setValue(false);

        expect(wrapper.emitted('update:applyToVariantCopies')).toEqual([[false]]);
    });
});
