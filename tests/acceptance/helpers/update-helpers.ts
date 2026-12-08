import fs from 'fs';
import path from 'path';
import { request } from '@playwright/test';
import { expect } from '@shopware-ag/acceptance-test-suite';
import type { FixtureTypes } from '@shopware-ag/acceptance-test-suite';

type AdminApiContext = FixtureTypes['AdminApiContext'];
// API responses are read loosely, the projection below decides which fields matter
// eslint-disable-next-line @typescript-eslint/no-explicit-any
type ApiRecord = Record<string, any>;

/**
 * Helpers for the update tests (https://github.com/shopware/shopware/issues/22863).
 *
 * PreUpdate.spec.ts seeds a fixed set of entities on the source shop and stores a snapshot of them.
 * PostUpdate.spec.ts reads the same entities on the updated shop and compares them with the snapshot.
 * The ids are fixed, so both runs find the same records, and seeding again only updates them.
 * Only plain Admin API and Store API calls are used, because the source shop runs an older Shopware
 * version (6.6 LTS or 6.7) than the acceptance test suite.
 */

export const UPDATE_SNAPSHOT_PATH = path.resolve(
    process.env.SHOPWARE_UPDATE_SNAPSHOT ?? 'pre-update-results/update-snapshot.json',
);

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

export interface UpdateSnapshot {
    sourceVersion: string;
    salesChannelId: string;
    orderId: string;
    entities: Record<string, unknown>;
}

interface Entity {
    id: string;
    [key: string]: unknown;
}

async function search<T = Entity>(api: AdminApiContext, entity: string, criteria: Record<string, unknown>): Promise<T[]> {
    const response = await api.post(`search/${entity}`, { data: criteria });
    expect(response.ok(), `search/${entity}: ${await response.text()}`).toBeTruthy();

    return ((await response.json()) as { data: T[] }).data;
}

async function first<T = Entity>(
    api: AdminApiContext,
    entity: string,
    filter: Record<string, unknown>[],
    sort: Record<string, unknown>[] = [],
): Promise<T> {
    const [result] = await search<T>(api, entity, { limit: 1, filter, sort });
    expect(result, `no ${entity} found for ${JSON.stringify(filter)}`).toBeDefined();

    return result;
}

async function sync(api: AdminApiContext, operations: Record<string, unknown>[]): Promise<void> {
    // no indexing-behavior header: the default indexes synchronously, and no queue worker runs on the source shop
    const response = await api.post('_action/sync', { data: operations });
    expect(response.ok(), `_action/sync: ${(await response.text()).slice(0, 1000)}`).toBeTruthy();
}

function upsert(entity: string, payload: Record<string, unknown>[]): Record<string, unknown> {
    return { key: `update-check-${entity}`, action: 'upsert', entity, payload };
}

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

const byJson = (a: unknown, b: unknown) => JSON.stringify(a).localeCompare(JSON.stringify(b));

const pickPrice = (prices: Record<string, unknown>[] | null | undefined) =>
    (prices ?? []).map(({ currencyId, gross, net, linked }) => ({ currencyId, gross, net, linked }));

/**
 * Reads the seeded entities and keeps only fields that the update must not change.
 * Generated values (timestamps, version ids, indexer results) are left out.
 */
export async function readUpdateEntities(api: AdminApiContext, orderId: string): Promise<Record<string, unknown>> {
    const products = await search<Entity & ApiRecord>(api, 'product', {
        ids: [UpdateIds.product, UpdateIds.variantRed, UpdateIds.variantBlue],
        associations: { options: {}, categories: {}, prices: {}, visibilities: {}, configuratorSettings: {} },
    });
    const [tax] = await search<ApiRecord>(api, 'tax', { ids: [UpdateIds.tax] });
    const [propertyGroup] = await search<ApiRecord>(api, 'property-group', {
        ids: [UpdateIds.propertyGroup],
        associations: { options: {} },
    });
    const [category] = await search<ApiRecord>(api, 'category', { ids: [UpdateIds.category] });
    const [rule] = await search<ApiRecord>(api, 'rule', {
        ids: [UpdateIds.rule],
        associations: { conditions: {} },
    });
    const [customer] = await search<ApiRecord>(api, 'customer', {
        ids: [UpdateIds.customer],
        associations: { addresses: { associations: { country: {} } }, group: {} },
    });
    const [promotion] = await search<ApiRecord>(api, 'promotion', {
        ids: [UpdateIds.promotion],
        associations: { discounts: {}, salesChannels: {} },
    });
    const [cmsPage] = await search<ApiRecord>(api, 'cms-page', {
        ids: [UpdateIds.cmsPage],
        associations: { sections: { associations: { blocks: { associations: { slots: {} } } } } },
    });
    const [order] = await search<ApiRecord>(api, 'order', {
        ids: [orderId],
        associations: {
            lineItems: {},
            orderCustomer: {},
            billingAddress: {},
            deliveries: { associations: { stateMachineState: {} } },
            transactions: { associations: { stateMachineState: {} } },
            stateMachineState: {},
        },
    });

    return {
        tax: tax && { id: tax.id, name: tax.name, taxRate: tax.taxRate },
        propertyGroup: propertyGroup && {
            id: propertyGroup.id,
            name: propertyGroup.name,
            options: (propertyGroup.options ?? [])
                .map(({ id, name, position }: ApiRecord) => ({ id, name, position }))
                .sort(byJson),
        },
        products: products
            .map((product) => ({
                id: product.id,
                parentId: product.parentId,
                productNumber: product.productNumber,
                name: product.name,
                description: product.description,
                active: product.active,
                stock: product.stock,
                taxId: product.taxId,
                price: pickPrice(product.price),
                options: (product.options ?? []).map((option: Entity) => option.id).sort(),
                configuratorSettings: (product.configuratorSettings ?? [])
                    .map(({ id, optionId }: ApiRecord) => ({ id, optionId }))
                    .sort(byJson),
                categories: (product.categories ?? []).map((item: Entity) => item.id).sort(),
                visibilities: (product.visibilities ?? [])
                    .map(({ salesChannelId, visibility }: Record<string, unknown>) => ({ salesChannelId, visibility }))
                    .sort(byJson),
                advancedPrices: (product.prices ?? []).map((item: ApiRecord) => ({
                    id: item.id,
                    ruleId: item.ruleId,
                    quantityStart: item.quantityStart,
                    price: pickPrice(item.price),
                })),
            }))
            .sort((a, b) => a.id.localeCompare(b.id)),
        category: category && {
            id: category.id,
            parentId: category.parentId,
            name: category.name,
            active: category.active,
        },
        rule: rule && {
            id: rule.id,
            name: rule.name,
            priority: rule.priority,
            conditions: (rule.conditions ?? []).map(({ type, value }: Record<string, unknown>) => ({ type, value })),
        },
        customer: customer && {
            id: customer.id,
            customerNumber: customer.customerNumber,
            email: customer.email,
            firstName: customer.firstName,
            lastName: customer.lastName,
            active: customer.active,
            groupId: customer.groupId,
            defaultBillingAddressId: customer.defaultBillingAddressId,
            defaultShippingAddressId: customer.defaultShippingAddressId,
            addresses: (customer.addresses ?? []).map((address: ApiRecord) => ({
                id: address.id,
                street: address.street,
                zipcode: address.zipcode,
                city: address.city,
                countryIso: address.country?.iso,
            })),
        },
        promotion: promotion && {
            id: promotion.id,
            name: promotion.name,
            active: promotion.active,
            useCodes: promotion.useCodes,
            code: promotion.code,
            salesChannels: (promotion.salesChannels ?? []).map(({ salesChannelId, priority }: Record<string, unknown>) => ({
                salesChannelId,
                priority,
            })),
            discounts: (promotion.discounts ?? []).map(({ id, scope, type, value }: Record<string, unknown>) => ({
                id,
                scope,
                type,
                value,
            })),
        },
        cmsPage: cmsPage && {
            id: cmsPage.id,
            name: cmsPage.name,
            type: cmsPage.type,
            sections: (cmsPage.sections ?? []).map((section: ApiRecord) => ({
                type: section.type,
                position: section.position,
                blocks: (section.blocks ?? []).map((block: ApiRecord) => ({
                    type: block.type,
                    position: block.position,
                    sectionPosition: block.sectionPosition,
                    slots: (block.slots ?? []).map((slot: ApiRecord) => ({
                        type: slot.type,
                        slot: slot.slot,
                        config: slot.config,
                    })),
                })),
            })),
        },
        order: order && {
            id: order.id,
            orderNumber: order.orderNumber,
            amountTotal: order.amountTotal,
            amountNet: order.amountNet,
            positionPrice: order.positionPrice,
            state: order.stateMachineState?.technicalName,
            customerEmail: order.orderCustomer?.email,
            billingCity: order.billingAddress?.city,
            lineItems: (order.lineItems ?? [])
                .map((item: ApiRecord) => ({
                    type: item.type,
                    productId: item.productId,
                    referencedId: item.referencedId,
                    label: item.label,
                    quantity: item.quantity,
                    unitPrice: item.unitPrice,
                    totalPrice: item.totalPrice,
                }))
                .sort(byJson),
            deliveryStates: (order.deliveries ?? []).map((item: ApiRecord) => item.stateMachineState?.technicalName),
            transactionStates: (order.transactions ?? []).map((item: ApiRecord) => item.stateMachineState?.technicalName),
        },
    };
}

export function writeUpdateSnapshot(snapshot: UpdateSnapshot): void {
    fs.mkdirSync(path.dirname(UPDATE_SNAPSHOT_PATH), { recursive: true });
    fs.writeFileSync(UPDATE_SNAPSHOT_PATH, JSON.stringify(snapshot, null, 2));
}

export function readUpdateSnapshot(): UpdateSnapshot {
    expect(
        fs.existsSync(UPDATE_SNAPSHOT_PATH),
        `no snapshot at ${UPDATE_SNAPSHOT_PATH}: run the PreUpdate project on the source shop first`,
    ).toBeTruthy();

    return JSON.parse(fs.readFileSync(UPDATE_SNAPSHOT_PATH, 'utf-8')) as UpdateSnapshot;
}
