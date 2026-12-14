import { test, translate } from '@fixtures/AcceptanceTest';

test(
    'Shop administrator should be able to delete a product in the administration.',
    { tag: '@Product' },
    async ({ ShopAdmin, TestDataService, AdminProductListing, DeleteProduct }) => {
        const product = await TestDataService.createBasicProduct();

        await ShopAdmin.goesTo(AdminProductListing.url([product.productNumber]));
        const productRow = await AdminProductListing.getProductRow(product.productNumber);
        await ShopAdmin.expects(productRow.productName).toHaveText(product.name);

        await ShopAdmin.attemptsTo(DeleteProduct(product.productNumber));

        await ShopAdmin.expects(productRow.productName).toBeHidden();
    },
);

test(
    'Shop administrator should be able to delete a digital product in the administration.',
    { tag: '@Product' },
    async ({ ShopAdmin, TestDataService, AdminProductListing, DeleteProduct }) => {
        const product = await TestDataService.createDigitalProduct();

        await ShopAdmin.goesTo(AdminProductListing.url([product.productNumber]));
        const productRow = await AdminProductListing.getProductRow(product.productNumber);
        await ShopAdmin.expects(productRow.productDigitalIndicator).toBeVisible();

        await ShopAdmin.attemptsTo(DeleteProduct(product.productNumber));

        await ShopAdmin.expects(productRow.productName).toBeHidden();
    },
);

test(
    'Shop administrator should be able to delete a duplicated product in the administration.',
    { tag: '@Product' },
    async ({
        ShopAdmin,
        IdProvider,
        TestDataService,
        AdminProductListing,
        AdminProductDetail,
        DuplicateProduct,
        DeleteProduct,
    }) => {
        const { id: uniqueId } = IdProvider.getIdPair();
        // The default name contains the product number, so the row of the copy would match the original's number too.
        const product = await TestDataService.createBasicProduct({ name: `Duplicated product - ${uniqueId}` });
        const duplicateName = `${product.name} ${translate('administration:product:detail.copySuffix')}`;
        let duplicateProductNumber: string;

        await test.step('Duplicate the product from the listing', async () => {
            await ShopAdmin.goesTo(AdminProductListing.url([product.productNumber]));
            await ShopAdmin.attemptsTo(DuplicateProduct(product.productNumber));

            await ShopAdmin.expects(AdminProductDetail.nameInput).toHaveValue(duplicateName);
            await ShopAdmin.expects(AdminProductDetail.productNumberInput).toHaveValue(/^\D*\d+$/);
            duplicateProductNumber = await AdminProductDetail.productNumberInput.inputValue();
        });

        await test.step('Delete the duplicate and validate that the original is still listed', async () => {
            // Both names contain the unique id, so this term lists the original and its copy.
            await ShopAdmin.goesTo(AdminProductListing.url([uniqueId]));
            const originalRow = await AdminProductListing.getProductRow(product.productNumber);
            const duplicateRow = await AdminProductListing.getProductRow(duplicateProductNumber);
            await ShopAdmin.expects(originalRow.productName).toHaveText(product.name);
            await ShopAdmin.expects(duplicateRow.productName).toHaveText(duplicateName);

            await ShopAdmin.attemptsTo(DeleteProduct(duplicateProductNumber));

            await ShopAdmin.expects(duplicateRow.productName).toBeHidden();
            await ShopAdmin.expects(originalRow.productName).toHaveText(product.name);
        });
    },
);
