import fs from 'fs';
import path from 'path';
import { expect } from '@shopware-ag/acceptance-test-suite';
import { search } from '@helpers/update/api';
import type { AdminApiContext, ApiRecord, Entity } from '@helpers/update/api';
import type { UpdateSeed } from '@helpers/update/seed';

export const UPDATE_SNAPSHOT_PATH = path.resolve(
    process.env.SHOPWARE_UPDATE_SNAPSHOT ?? 'pre-update-results/update-snapshot.json',
);

export interface UpdateSnapshot {
    sourceVersion: string;
    salesChannelId: string;
    seed: UpdateSeed;
    orderId: string;
    entities: Record<string, unknown>;
}

const byJson = (a: unknown, b: unknown) => JSON.stringify(a).localeCompare(JSON.stringify(b));

const pickPrice = (prices: Record<string, unknown>[] | null | undefined) =>
    (prices ?? []).map(({ currencyId, gross, net, linked }) => ({ currencyId, gross, net, linked }));

/**
 * Reads the seeded entities and keeps only fields that the update must not change.
 * Generated values (timestamps, version ids, indexer results) are left out.
 */
export async function readUpdateEntities(
    api: AdminApiContext,
    { ids }: UpdateSeed,
    orderId: string,
): Promise<Record<string, unknown>> {
    const products = await search<Entity & ApiRecord>(api, 'product', {
        ids: [ids.product, ...ids.variants],
        associations: { options: {}, categories: {}, prices: {}, visibilities: {}, configuratorSettings: {} },
    });
    const [tax] = await search<ApiRecord>(api, 'tax', { ids: [ids.tax] });
    const [propertyGroup] = await search<ApiRecord>(api, 'property-group', {
        ids: [ids.propertyGroup],
        associations: { options: {} },
    });
    const [category] = await search<ApiRecord>(api, 'category', { ids: [ids.category] });
    const [rule] = await search<ApiRecord>(api, 'rule', {
        ids: [ids.rule],
        associations: { conditions: {} },
    });
    const [customer] = await search<ApiRecord>(api, 'customer', {
        ids: [ids.customer],
        associations: { addresses: { associations: { country: {} } }, group: {} },
    });
    const [promotion] = await search<ApiRecord>(api, 'promotion', {
        ids: [ids.promotion],
        associations: { discounts: {}, salesChannels: {} },
    });
    const [cmsPage] = await search<ApiRecord>(api, 'cms-page', {
        ids: [ids.cmsPage],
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
            conditions: (rule.conditions ?? [])
                .map(({ type, value }: Record<string, unknown>) => ({ type, value }))
                .sort(byJson),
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
