import { request } from '@playwright/test';
import { expect } from '@shopware-ag/acceptance-test-suite';
import { first, sync, upsert } from '@helpers/update/api';
import type { AdminApiContext, Entity } from '@helpers/update/api';

/**
 * Data for the update tests (https://github.com/shopware/shopware/issues/22863).
 *
 * PreUpdate.spec.ts seeds a fixed set of entities on the source shop, snapshot.ts stores them,
 * and PostUpdate.spec.ts compares the same entities on the updated shop with that snapshot.
 * The ids are fixed, so both runs find the same records, and seeding again only updates them.
 * TestDataService is not used: it creates random ids and deletes its records when the test ends,
 * but these records have to survive the update. The ATS does not export its Store API context.
 */

export const UpdateIds = {
    tax: '01936b3c0e7a7c1a8e2b4f6a00000001',
    rule: '01936b3c0e7a7c1a8e2b4f6a00000002',
    category: '01936b3c0e7a7c1a8e2b4f6a00000003',
    propertyGroup: '01936b3c0e7a7c1a8e2b4f6a00000004',
    optionRed: '01936b3c0e7a7c1a8e2b4f6a00000005',
    optionBlue: '01936b3c0e7a7c1a8e2b4f6a00000006',
    product: '01936b3c0e7a7c1a8e2b4f6a00000007',
    variantRed: '01936b3c0e7a7c1a8e2b4f6a00000008',
    variantBlue: '01936b3c0e7a7c1a8e2b4f6a00000009',
    advancedPrice: '01936b3c0e7a7c1a8e2b4f6a0000000a',
    customer: '01936b3c0e7a7c1a8e2b4f6a0000000b',
    customerAddress: '01936b3c0e7a7c1a8e2b4f6a0000000c',
    promotion: '01936b3c0e7a7c1a8e2b4f6a0000000d',
    promotionDiscount: '01936b3c0e7a7c1a8e2b4f6a0000000e',
    cmsPage: '01936b3c0e7a7c1a8e2b4f6a0000000f',
    configuratorRed: '01936b3c0e7a7c1a8e2b4f6a00000010',
    configuratorBlue: '01936b3c0e7a7c1a8e2b4f6a00000011',
    visibility: '01936b3c0e7a7c1a8e2b4f6a00000012',
    ruleCondition: '01936b3c0e7a7c1a8e2b4f6a00000013',
    promotionSalesChannel: '01936b3c0e7a7c1a8e2b4f6a00000014',
    cmsSection: '01936b3c0e7a7c1a8e2b4f6a00000015',
    cmsBlock: '01936b3c0e7a7c1a8e2b4f6a00000016',
    cmsSlot: '01936b3c0e7a7c1a8e2b4f6a00000017',
} as const;

export const UpdateCustomer = {
    email: 'update-check@example.com',
    password: 'shopware-update-check',
};

export const UPDATE_PROMOTION_CODE = 'UPDATECHECK10';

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
 * Creates or updates the entities that the update must keep: a product with two variants, prices and
 * an advanced price, a category, a rule, a customer with address, a promotion and a CMS page.
 */
export async function seedUpdateData(api: AdminApiContext, context: StorefrontContext): Promise<void> {
    const salutation = await first(api, 'salutation', [
        { type: 'equals', field: 'salutationKey', value: 'mr' },
    ]);
    const price = (gross: number) => [
        { currencyId: context.currencyId, gross, net: Math.round((gross / 1.19) * 100) / 100, linked: true },
    ];

    await sync(api, [
        upsert('tax', [{ id: UpdateIds.tax, name: 'Update check tax', taxRate: 19 }]),
        upsert('rule', [
            {
                id: UpdateIds.rule,
                name: 'Update check rule',
                priority: 100,
                conditions: [{ id: UpdateIds.ruleCondition, type: 'alwaysValid' }],
            },
        ]),
        upsert('category', [
            {
                id: UpdateIds.category,
                parentId: context.navigationCategoryId,
                name: 'Update check category',
                active: true,
            },
        ]),
        upsert('property_group', [
            {
                id: UpdateIds.propertyGroup,
                name: 'Update check color',
                options: [
                    { id: UpdateIds.optionRed, name: 'Update red', position: 1 },
                    { id: UpdateIds.optionBlue, name: 'Update blue', position: 2 },
                ],
            },
        ]),
    ]);

    await sync(api, [
        upsert('product', [
            {
                id: UpdateIds.product,
                productNumber: 'UPDATE-CHECK',
                name: 'Update check product',
                description: 'Created before the update by PreUpdate.spec.ts.',
                stock: 100,
                active: true,
                taxId: UpdateIds.tax,
                price: price(20),
                categories: [{ id: UpdateIds.category }],
                visibilities: [{ id: UpdateIds.visibility, salesChannelId: context.salesChannelId, visibility: 30 }],
                configuratorSettings: [
                    { id: UpdateIds.configuratorRed, optionId: UpdateIds.optionRed },
                    { id: UpdateIds.configuratorBlue, optionId: UpdateIds.optionBlue },
                ],
                prices: [
                    {
                        id: UpdateIds.advancedPrice,
                        ruleId: UpdateIds.rule,
                        quantityStart: 1,
                        price: price(18),
                    },
                ],
            },
        ]),
    ]);

    await sync(api, [
        upsert('product', [
            {
                id: UpdateIds.variantRed,
                parentId: UpdateIds.product,
                productNumber: 'UPDATE-CHECK.RED',
                stock: 50,
                options: [{ id: UpdateIds.optionRed }],
            },
            {
                id: UpdateIds.variantBlue,
                parentId: UpdateIds.product,
                productNumber: 'UPDATE-CHECK.BLUE',
                stock: 50,
                options: [{ id: UpdateIds.optionBlue }],
            },
        ]),
        upsert('customer', [
            {
                id: UpdateIds.customer,
                customerNumber: 'UPDATE-CHECK',
                email: UpdateCustomer.email,
                password: UpdateCustomer.password,
                firstName: 'Update',
                lastName: 'Check',
                active: true,
                salutationId: salutation.id,
                groupId: context.customerGroupId,
                salesChannelId: context.salesChannelId,
                defaultPaymentMethodId: context.paymentMethodId,
                defaultBillingAddressId: UpdateIds.customerAddress,
                defaultShippingAddressId: UpdateIds.customerAddress,
                addresses: [
                    {
                        id: UpdateIds.customerAddress,
                        salutationId: salutation.id,
                        firstName: 'Update',
                        lastName: 'Check',
                        street: 'Ebbinghoff 10',
                        zipcode: '48624',
                        city: 'Schöppingen',
                        countryId: context.countryId,
                    },
                ],
            },
        ]),
        upsert('promotion', [
            {
                id: UpdateIds.promotion,
                name: 'Update check promotion',
                active: true,
                useCodes: true,
                code: UPDATE_PROMOTION_CODE,
                salesChannels: [
                    { id: UpdateIds.promotionSalesChannel, salesChannelId: context.salesChannelId, priority: 1 },
                ],
                discounts: [
                    {
                        id: UpdateIds.promotionDiscount,
                        scope: 'cart',
                        type: 'percentage',
                        value: 10,
                        considerAdvancedRules: false,
                    },
                ],
            },
        ]),
        upsert('cms_page', [
            {
                id: UpdateIds.cmsPage,
                name: 'Update check landing page',
                type: 'landingpage',
                sections: [
                    {
                        id: UpdateIds.cmsSection,
                        type: 'default',
                        position: 0,
                        blocks: [
                            {
                                id: UpdateIds.cmsBlock,
                                type: 'text',
                                position: 0,
                                sectionPosition: 'main',
                                slots: [
                                    {
                                        id: UpdateIds.cmsSlot,
                                        type: 'text',
                                        slot: 'content',
                                        config: { content: { source: 'static', value: '<p>Update check</p>' } },
                                    },
                                ],
                            },
                        ],
                    },
                ],
            },
        ]),
    ]);
}

/**
 * Places an order through the Store API as the seeded customer: two blue variants and the promotion.
 * The Store API is the same on every source version, unlike the Storefront markup.
 */
export async function placeStoreApiOrder(context: StorefrontContext): Promise<string> {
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
            data: { username: UpdateCustomer.email, password: UpdateCustomer.password },
        });
        expect(loginResponse.ok(), `account/login: ${await loginResponse.text()}`).toBeTruthy();
        const headers = { 'sw-context-token': loginResponse.headers()['sw-context-token'] };

        const cartResponse = await storeApi.post('checkout/cart/line-item', {
            headers,
            data: {
                items: [
                    { type: 'product', referencedId: UpdateIds.variantBlue, quantity: 2 },
                    { type: 'promotion', referencedId: UPDATE_PROMOTION_CODE },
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
