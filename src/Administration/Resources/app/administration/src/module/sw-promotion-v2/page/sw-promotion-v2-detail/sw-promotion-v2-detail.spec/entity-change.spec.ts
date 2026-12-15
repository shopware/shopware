/**
 * @sw-package checkout
 */
import { shallowMount } from '@vue/test-utils';
import { h } from 'vue';
import { createMemoryHistory, createRouter } from 'vue-router';
import type { EntityChange } from 'src/app/service/entity-change.service';
import type { Extension } from 'src/app/store/extensions.store';

const copilot: Extension = { name: 'SwagCopilot', baseUrl: 'https://copilot.example', permissions: {}, type: 'app' };
const testGlobals = global as typeof globalThis & {
    activeAclRoles: string[];
    repositoryFactoryMock: { responses: { addResponse(response: { method: string; url: string; response: object }): void } };
};

function promotionOnServer(name: string): void {
    const relationship = (association: string) => ({
        data: [],
        links: { related: `/promotion/promotionId/${association}` },
    });

    testGlobals.repositoryFactoryMock.responses.addResponse({
        method: 'POST',
        url: '/search/promotion',
        response: {
            data: [
                {
                    id: 'promotionId',
                    type: 'promotion',
                    attributes: { name, orderCount: 0, extensions: {} },
                    relationships: { discounts: relationship('discounts'), setgroups: relationship('setgroups') },
                },
            ],
            included: [],
        },
    });
}

async function openPromotion() {
    const router = createRouter({
        history: createMemoryHistory(),
        routes: ['sw.promotion.v2.index', 'sw.promotion.v2.detail.base'].map((name) => ({
            name,
            path: `/${name}`,
            component: { render: () => h('div') },
        })),
    });
    await router.push({ name: 'sw.promotion.v2.detail.base' });

    const wrapper = shallowMount(await wrapTestComponent('sw-promotion-v2-detail', { sync: true }), {
        props: { promotionId: 'promotionId' },
        global: {
            plugins: [router],
            stubs: { 'sw-page': { template: '<div><slot name="smart-bar-header" /></div>' } },
        },
    });
    await flushPromises();

    return { wrapper, router };
}

async function publish(operation: EntityChange['operation']): Promise<void> {
    Shopware.Service('entityChangeService').publish([{ entity: 'promotion', ids: ['promotionId'], operation }], copilot);
    await flushPromises();
}

function growlNotifications() {
    return Object.values(Shopware.Store.get('notification').growlNotifications);
}

describe('src/module/sw-promotion-v2/page/sw-promotion-v2-detail/entity-change', () => {
    beforeEach(() => {
        testGlobals.activeAclRoles = [];
        Shopware.Store.get('notification').growlNotifications = {};
        promotionOnServer('Summer sale');
    });

    /** @characterization */
    it('should show the promotion as an app changed it', async () => {
        const { wrapper } = await openPromotion();
        promotionOnServer('Winter sale');

        await publish('upsert');

        expect(wrapper.find('h2').text()).toBe('Winter sale');
    });

    /** @characterization */
    it('should offer a reload instead of reloading when the promotion has unsaved edits', async () => {
        const { wrapper } = await openPromotion();
        // The store state is typed after its initial `null`
        (Shopware.Store.get('swPromotionDetail').promotion as unknown as EntitySchema.Entity<'promotion'>).name =
            'Autumn sale';
        promotionOnServer('Winter sale');

        await publish('upsert');

        expect(wrapper.find('h2').text()).toBe('Autumn sale');
        expect(growlNotifications()).toEqual([
            expect.objectContaining({
                title: 'global.entity-change.titleChangedByAnApp',
                actions: [expect.objectContaining({ label: 'global.entity-change.buttonReload' })],
            }),
        ]);
    });

    /** @characterization */
    it('should open the promotion listing with a notification when an app deletes the promotion', async () => {
        const { router } = await openPromotion();

        await publish('delete');

        expect(router.currentRoute.value.name).toBe('sw.promotion.v2.index');
        expect(growlNotifications()).toEqual([
            expect.objectContaining({ title: 'global.entity-change.titleDeletedByAnApp' }),
        ]);
    });
});
