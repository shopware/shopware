import { test, expect } from '@fixtures/AcceptanceTest';

test(
    'As a merchant, I want to add property options to variants in bulk without losing the properties they inherit.',
    { tag: '@Product' },
    async ({ TestDataService, ShopAdmin, AdminProductDetail, AdminProductBulkEdit, AdminApiContext }) => {
        test.slow();

        const inheritedGroup = await TestDataService.createColorPropertyGroup();
        const inheritedOptions = (await TestDataService.getPropertyGroupOptions(inheritedGroup.id)).slice(0, 2);
        const addedGroup = await TestDataService.createTextPropertyGroup();
        const [optionToAdd] = await TestDataService.getPropertyGroupOptions(addedGroup.id);
        const ownGroup = await TestDataService.createTextPropertyGroup();
        const [ownOption] = await TestDataService.getPropertyGroupOptions(ownGroup.id);

        const parentProduct = await TestDataService.createBasicProduct({
            properties: inheritedOptions.map((option) => ({ id: option.id })),
        });
        const variantGroup = await TestDataService.createTextPropertyGroup();
        const variants = await TestDataService.createVariantProducts(parentProduct, [variantGroup]);
        const [overridingVariant, ...inheritingVariants] = variants;

        const overrideResponse = await AdminApiContext.patch(`product/${overridingVariant.id}`, {
            data: { properties: [{ id: ownOption.id }] },
        });
        expect(overrideResponse.ok()).toBeTruthy();

        await test.step('Open the bulk edit for all variants.', async () => {
            await ShopAdmin.goesTo(AdminProductDetail.url(parentProduct.id));
            await AdminProductDetail.variantsTabLink.click();

            const variantsOverview = ShopAdmin.page.locator('.sw-product-variants-overview');
            await variantsOverview.getByLabel('Select all').getByRole('checkbox').check();
            await variantsOverview.getByRole('link', { name: 'Bulk edit' }).click();
            await ShopAdmin.page.getByRole('button', { name: 'Start bulk edit' }).click();
        });

        await test.step('Add a property option to the variants.', async () => {
            const propertiesField = ShopAdmin.page.locator('.sw-bulk-edit-change-field-properties');
            await propertiesField.getByRole('checkbox').first().check();
            await propertiesField.locator('.sw-bulk-edit-change-type__selection .sw-single-select__selection-text').click();
            await (await AdminProductBulkEdit.getDropdownEntry('Add')).click();
            await propertiesField.getByLabel('Unlink inheritance').click();
            await propertiesField.getByRole('button', { name: 'Configure properties' }).click();

            const addPropertiesModal = ShopAdmin.page.locator('.sw-product-add-properties-modal');
            await addPropertiesModal.getByPlaceholder('Search values...').fill(addedGroup.name);
            await addPropertiesModal
                .locator('.sw-property-search__search-selection__option_grid')
                .getByRole('row', { name: `${addedGroup.name} / ${optionToAdd.name}` })
                .getByRole('checkbox')
                .check();
            await addPropertiesModal.locator('.sw-product-add-properties-modal__button-save').click();
            await ShopAdmin.expects(propertiesField.locator('.sw-product-properties__list')).toContainText(optionToAdd.name);
        });

        await test.step('Apply the bulk edit.', async () => {
            await AdminProductBulkEdit.applyChangesButton.click();
            await AdminProductBulkEdit.confirmModalApplyChangesButton.click();
            await ShopAdmin.expects(AdminProductBulkEdit.confirmModalSuccessHeader).toBeVisible();
        });

        await test.step('Confirm that each variant keeps the options it had and has the added one.', async () => {
            const response = await AdminApiContext.post('search/product', {
                data: {
                    ids: variants.map((variant) => variant.id),
                    associations: { properties: {} },
                },
            });
            expect(response.ok()).toBeTruthy();

            const { data } = (await response.json()) as { data: { id: string; properties?: { id: string }[] }[] };
            const optionIdsOf = (productId: string) =>
                (data.find((product) => product.id === productId)?.properties ?? []).map((option) => option.id).sort();

            for (const variant of inheritingVariants) {
                expect(optionIdsOf(variant.id)).toEqual(
                    [...inheritedOptions.map((option) => option.id), optionToAdd.id].sort(),
                );
            }
            expect(optionIdsOf(overridingVariant.id)).toEqual([ownOption.id, optionToAdd.id].sort());
        });
    },
);
