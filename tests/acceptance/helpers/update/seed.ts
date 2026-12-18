import { request } from '@playwright/test';
import { expect } from '@shopware-ag/acceptance-test-suite';
import type { FixtureTypes } from '@shopware-ag/acceptance-test-suite';
import { first } from '@helpers/update/api';
import type { AdminApiContext, Entity } from '@helpers/update/api';

/**
 * Data for the update tests (https://github.com/shopware/shopware/issues/22863).
 *
 * PreUpdate.spec.ts creates the entities with the TestDataService on the source shop, turns its cleanup off
 * so they survive the update, and stores their ids in the snapshot (snapshot.ts).
 * PostUpdate.spec.ts reads the same ids on the updated shop and compares the entities with the snapshot.
 * The Store API calls use a plain request context, because the ATS does not export its Store API context.
 */

type TestDataService = FixtureTypes['TestDataService'];

export interface UpdateSeed {
    ids: {
        tax: string;
        rule: string;
        category: string;
        propertyGroup: string;
        product: string;
        variants: string[];
        variantBlue: string;
        customer: string;
        promotion: string;
        cmsPage: string;
    };
    customer: { email: string; password: string };
    promotionCode: string;
}

const STOREFRONT_TYPE_ID = '8a243080f92e4c719546314b577cf82b';
export interface StorefrontContext {
    salesChannelId: string;
    accessKey: string;
    navigationCategoryId: string;
    customerGroupId: string;
    countryId: string;
    currencyId: string;
    languageId: string;
    paymentMethodId: string;
}

/**
 * The Storefront sales channel that `system:install --basic-setup` creates for APP_URL: the oldest active one,
 * or the one with the given id. Other tests create more Storefront sales channels on the same shop.
 */
export async function getStorefrontContext(api: AdminApiContext, salesChannelId?: string): Promise<StorefrontContext> {
    const salesChannel = await first<Entity & Record<string, string>>(
        api,
        'sales-channel',
        salesChannelId
            ? [{ type: 'equals', field: 'id', value: salesChannelId }]
            : [
                  { type: 'equals', field: 'typeId', value: STOREFRONT_TYPE_ID },
                  { type: 'equals', field: 'active', value: true },
              ],
        [{ field: 'createdAt', order: 'ASC' }],
    );
    const paymentMethod = await first(api, 'payment-method', [
        { type: 'contains', field: 'handlerIdentifier', value: 'InvoicePayment' },
    ]);

    return {
        salesChannelId: salesChannel.id,
        accessKey: salesChannel.accessKey,
        navigationCategoryId: salesChannel.navigationCategoryId,
        customerGroupId: salesChannel.customerGroupId,
        countryId: salesChannel.countryId,
        currencyId: salesChannel.currencyId,
        languageId: salesChannel.languageId,
        paymentMethodId: paymentMethod.id,
    };
}

/**
 * Creates the entities that the update must keep: a product with variants, prices and an advanced price,
 * a category, a rule, a customer with address, a promotion and a CMS page.
 */
export async function seedUpdateData(
    DataService: TestDataService,
    api: AdminApiContext,
    context: StorefrontContext,
): Promise<UpdateSeed> {
    // the records have to survive the update, PostUpdate.spec.ts reads them again
    DataService.setCleanUp(false);

    const price = (gross: number) => [
        { currencyId: context.currencyId, gross, net: Math.round((gross / 1.19) * 100) / 100, linked: true },
    ];

    const tax = await DataService.createTaxRate({ name: 'Update check tax', taxRate: 19 });
    const rule = await DataService.createBasicRule({ name: 'Update check rule' }, { type: 'alwaysValid', value: {} });
    const category = await DataService.createCategory({ name: 'Update check category' }, context.navigationCategoryId);
    const propertyGroup = await DataService.createColorPropertyGroup({ name: 'Update check color' });
    const product = await DataService.createBasicProduct(
        {
            name: 'Update check product',
            description: 'Created before the update by PreUpdate.spec.ts.',
            stock: 100,
            price: price(20),
            purchasePrices: undefined,
            categories: [{ id: category.id }],
            visibilities: [{ salesChannelId: context.salesChannelId, visibility: 30 }],
            prices: [{ ruleId: rule.id, quantityStart: 1, quantityEnd: null, price: price(18) }],
        },
        tax.id,
        context.currencyId,
    );
    // the variants inherit name, prices, tax, categories and visibilities from the parent
    const variants = await DataService.createVariantProducts(product, [propertyGroup], {
        stock: 50,
        name: undefined,
        description: undefined,
        taxId: undefined,
        price: undefined,
        purchasePrices: undefined,
        categories: undefined,
        visibilities: undefined,
    });
    const blueOption = await first(api, 'property-group-option', [
        { type: 'equals', field: 'groupId', value: propertyGroup.id },
        { type: 'equals', field: 'name', value: 'Blue' },
    ]);
    const variantBlue = variants.find((variant) => (variant.optionIds ?? []).includes(blueOption.id));
    expect(variantBlue, 'blue variant').toBeDefined();

    const customer = await DataService.createCustomer({ firstName: 'Update', lastName: 'Check' }, 'mr', {
        id: context.salesChannelId,
        customerGroupId: context.customerGroupId,
        languageId: context.languageId,
        countryId: context.countryId,
        paymentMethodId: context.paymentMethodId,
    } as unknown as Parameters<TestDataService['createCustomer']>[2]);
    const promotion = await DataService.createPromotionWithCode({ name: 'Update check promotion' }, context.salesChannelId);
    const cmsPage = await DataService.createBasicPageLayout('landingpage', { name: 'Update check landing page' });

    return {
        ids: {
            tax: tax.id,
            rule: rule.id,
            category: category.id,
            propertyGroup: propertyGroup.id,
            product: product.id,
            variants: variants.map((variant) => variant.id),
            variantBlue: variantBlue.id,
            customer: customer.id,
            promotion: promotion.id,
            cmsPage: cmsPage.id,
        },
        customer: { email: customer.email, password: customer.password },
        promotionCode: promotion.code,
    };
}

/**
 * Places an order through the Store API as the seeded customer: two blue variants and the promotion code.
 * The Store API is the same on every source version, unlike the Storefront markup.
 */
export async function placeStoreApiOrder(context: StorefrontContext, seed: UpdateSeed): Promise<string> {
    const storeApi = await request.newContext({
        baseURL: `${process.env.APP_URL.replace(/\/+$/, '')}/store-api/`,
        ignoreHTTPSErrors: true,
        extraHTTPHeaders: {
            Accept: 'application/json',
            'sw-access-key': context.accessKey,
            'sw-language-id': context.languageId,
        },
    });

    try {
        const loginResponse = await storeApi.post('account/login', {
            data: { username: seed.customer.email, password: seed.customer.password },
        });
        expect(loginResponse.ok(), `account/login: ${await loginResponse.text()}`).toBeTruthy();
        const headers = { 'sw-context-token': loginResponse.headers()['sw-context-token'] };

        const cartResponse = await storeApi.post('checkout/cart/line-item', {
            headers,
            data: {
                items: [
                    { type: 'product', referencedId: seed.ids.variantBlue, quantity: 2 },
                    { type: 'promotion', referencedId: seed.promotionCode },
                ],
            },
        });
        expect(cartResponse.ok(), `checkout/cart/line-item: ${await cartResponse.text()}`).toBeTruthy();
        const cart = (await cartResponse.json()) as {
            lineItems: { type: string }[];
            errors: Record<string, { level: number; message: string }>;
        };
        const blockingErrors = Object.values(cart.errors ?? {}).filter((error) => error.level >= 20);
        expect(blockingErrors, 'blocking cart errors').toEqual([]);
        expect(cart.lineItems.map((item) => item.type).sort(), 'cart line item types').toEqual(['product', 'promotion']);

        const orderResponse = await storeApi.post('checkout/order', { headers, data: {} });
        expect(orderResponse.ok(), `checkout/order: ${await orderResponse.text()}`).toBeTruthy();

        return ((await orderResponse.json()) as { id: string }).id;
    } finally {
        await storeApi.dispose();
    }
}
