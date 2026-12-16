import { test } from '@fixtures/AcceptanceTest';

test(
    'Shop administrator should be able to update a product in the administration.',
    { tag: '@Product' },
    async ({
        ShopAdmin,
        IdProvider,
        TestDataService,
        DefaultSalesChannel,
        AdminProductListing,
        AdminProductDetail,
        UploadImage,
        SaveProduct,
    }) => {
        const { id: uniqueId } = IdProvider.getIdPair();
        const initialDescription = `Description of ${uniqueId}`;
        const category = await TestDataService.createCategory();
        // The product starts without assignments so that both of them are made through the administration.
        const product = await TestDataService.createBasicProduct({
            // The Meteor text editor only edits markup it supports, a plain text description locks it.
            description: `<p>${initialDescription}</p>`,
            stock: 10,
            categories: [],
            visibilities: [],
        });

        const imageName = `ats-image-${uniqueId}`;
        const updatedDescription = `Updated description of ${product.name}`;
        const updatedGrossPrice = '149.99';
        const updatedStock = '77';

        await ShopAdmin.goesTo(AdminProductDetail.url(product.id));

        await test.step('Update price and stock', async () => {
            await ShopAdmin.fillsIn(AdminProductDetail.priceGrossInput, updatedGrossPrice);
            await ShopAdmin.fillsIn(AdminProductDetail.stockInput, updatedStock);
        });

        await test.step('Assign a Sales Channel and a category', async () => {
            // The Sales Channel select opens its result list on click, typing alone does not open it.
            await AdminProductDetail.saleChannelsSearchInput.click();
            await ShopAdmin.fillsIn(AdminProductDetail.saleChannelsSearchInput, DefaultSalesChannel.salesChannel.name);
            await AdminProductDetail.saleChannelSearchResult(DefaultSalesChannel.salesChannel.name).click();

            await ShopAdmin.fillsIn(AdminProductDetail.categoriesSearchInput, category.name);
            await AdminProductDetail.categorySearchResult(category.name).click();
        });

        await test.step('Upload a product image', async () => {
            await ShopAdmin.attemptsTo(UploadImage(imageName));
        });

        // Last before saving: the Meteor text editor drops input made while it is still initialising.
        await test.step('Update description', async () => {
            // The editor sets its content once the product is loaded, which would overwrite earlier input.
            await ShopAdmin.expects(AdminProductDetail.descriptionEditor).toHaveText(initialDescription);
            // Filled directly: the Meteor text editor has no visible focus indicator, which fails the a11y check of fillsIn.
            await AdminProductDetail.descriptionEditor.fill(updatedDescription);
            await ShopAdmin.expects(AdminProductDetail.descriptionEditor).toHaveText(updatedDescription);
        });

        await test.step('Save the product', async () => {
            await ShopAdmin.attemptsTo(SaveProduct());
        });

        await test.step('Validate the updated stock in the product listing', async () => {
            await ShopAdmin.goesTo(AdminProductListing.url([product.productNumber]));
            const productRow = await AdminProductListing.getProductRow(product.productNumber);

            await ShopAdmin.expects(productRow.productStock).toHaveText(updatedStock);
        });

        await test.step('Validate the updated data on the product detail page', async () => {
            // Coming back from the listing loads the product from the server again, without re-booting the Administration.
            await ShopAdmin.goesTo(AdminProductDetail.url(product.id));

            await ShopAdmin.expects(AdminProductDetail.descriptionEditor).toHaveText(updatedDescription);
            await ShopAdmin.expects(AdminProductDetail.priceGrossInput).toHaveValue(updatedGrossPrice);
            await ShopAdmin.expects(AdminProductDetail.stockInput).toHaveValue(updatedStock);
            await ShopAdmin.expects(AdminProductDetail.selectedCategory).toContainText(category.name);
            await ShopAdmin.expects(AdminProductDetail.selectedSaleChannel).toHaveText(
                DefaultSalesChannel.salesChannel.name,
            );
            await ShopAdmin.expects(AdminProductDetail.productImage.first()).toHaveAttribute('alt', imageName);
        });
    },
);
