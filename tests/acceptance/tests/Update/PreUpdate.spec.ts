import { test, expect } from '@fixtures/AcceptanceTest';
import { getStorefrontContext, placeStoreApiOrder, seedUpdateData } from '@helpers/update/seed';
import { readUpdateEntities, writeUpdateSnapshot } from '@helpers/update/snapshot';

// Runs on the source shop before Update.spec.ts. PostUpdate.spec.ts compares the stored snapshot with
// the same entities on the updated shop (https://github.com/shopware/shopware/issues/22863).
test(
    `Create the update check data on the Shopware ${process.env.SHOPWARE_UPDATE_FROM} instance.`,
    { tag: '@PreUpdate' },
    async ({ AdminApiContext, TestDataService, InstanceMeta }) => {
        const context = await getStorefrontContext(AdminApiContext);

        const seed = await test.step('Create the entities with the TestDataService', async () => {
            return seedUpdateData(TestDataService, AdminApiContext, context);
        });

        const orderId = await test.step('Place an order through the Store API', async () => {
            return placeStoreApiOrder(context, seed);
        });

        await test.step('Store the snapshot', async () => {
            const entities = await readUpdateEntities(AdminApiContext, seed, orderId);

            expect(
                Object.entries(entities)
                    .filter(([, value]) => !value)
                    .map(([key]) => key),
                'missing entities',
            ).toEqual([]);
            expect(entities.products, 'parent product and its variants').toHaveLength(seed.ids.variants.length + 1);

            writeUpdateSnapshot({
                sourceVersion: InstanceMeta.version,
                salesChannelId: context.salesChannelId,
                seed,
                orderId,
                entities,
            });
        });
    },
);
