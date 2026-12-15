/**
 * @sw-package checkout
 */
import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import type { AxiosInstance } from 'axios';
import type MockAdapter from 'axios-mock-adapter';
import { defineComponent, h } from 'vue';
import { createMemoryHistory, createRouter } from 'vue-router';
import type { EntityChange } from 'src/app/service/entity-change.service';
import type { Extension } from 'src/app/store/extensions.store';

const copilot: Extension = { name: 'SwagCopilot', baseUrl: 'https://copilot.example', permissions: {}, type: 'app' };

/** @private */
export const testGlobals = global as typeof globalThis & {
    activeAclRoles: string[];
    repositoryFactoryMock: {
        httpClient: AxiosInstance;
        clientMock: MockAdapter;
        responses: { addResponse(response: { method: string; url: string; status?: number; response: object }): void };
    };
};

/**
 * The view in the page's router view: it gets the promotion and emits the views' events.
 * @private
 */
export const promotionView = defineComponent({ props: ['promotion'], render: () => h('div') });

/**
 * The promotion `promotionId` on the server, with `attributes`, or no promotion for `null`.
 * @private
 */
export function promotionOnServer(attributes: Record<string, unknown> | null): void {
    const relationship = (association: string) => ({
        data: [],
        links: { related: `/promotion/promotionId/${association}` },
    });
    const promotion = {
        id: 'promotionId',
        type: 'promotion',
        attributes: { orderCount: 0, extensions: {}, ...attributes },
        relationships: { discounts: relationship('discounts'), setgroups: relationship('setgroups') },
    };

    testGlobals.repositoryFactoryMock.responses.addResponse({
        method: 'POST',
        url: '/search/promotion',
        response: { data: attributes ? [promotion] : [], included: [] },
    });
}

/** @private */
export function serverAcceptsSaves(): void {
    const { responses } = testGlobals.repositoryFactoryMock;
    responses.addResponse({ method: 'PATCH', url: '/promotion/promotionId', status: 204, response: {} });
    responses.addResponse({ method: 'DELETE', url: '/promotion-setgroup/setGroupId', status: 204, response: {} });
}

/** @private */
export async function openPromotion() {
    const router = createRouter({
        history: createMemoryHistory(),
        routes: ['sw.promotion.v2.index', 'sw.promotion.v2.detail.base'].map((name) => ({
            name,
            path: `/${name}`,
            component: promotionView,
        })),
    });
    await router.push({ name: 'sw.promotion.v2.detail.base' });

    const wrapper = mount(await wrapTestComponent('sw-promotion-v2-detail', { sync: true }), {
        props: { promotionId: 'promotionId' },
        global: {
            plugins: [router],
            mocks: { $router: router },
            stubs: {
                'sw-page': {
                    template: `<div>
                        <slot name="smart-bar-header" />
                        <slot name="smart-bar-actions" />
                        <slot name="language-switch" />
                        <slot name="content" />
                    </div>`,
                },
                'sw-card-view': { template: '<div><slot /></div>' },
            },
        },
    });
    await flushPromises();

    return { wrapper, router };
}

/** @private */
export function displayedPromotion(wrapper: VueWrapper): EntitySchema.Entity<'promotion'> {
    return wrapper.getComponent(promotionView).props('promotion') as EntitySchema.Entity<'promotion'>;
}

/** @private */
export function removeSetGroup(): void {
    Shopware.Store.get('swPromotionDetail').setGroupIdsDelete = ['setGroupId'] as never[];
}

/** @private */
export async function publish(operation: EntityChange['operation'], ids = ['promotionId']): Promise<void> {
    Shopware.Service('entityChangeService').publish([{ entity: 'promotion', ids, operation }], copilot);
    await flushPromises();
}

/**
 * Holds the server's answers until the returned function releases them.
 * @private
 */
export function holdResponses(): () => Promise<void> {
    const { interceptors } = testGlobals.repositoryFactoryMock.httpClient;
    let release = () => {};
    const released = new Promise<void>((resolve) => {
        release = resolve;
    });
    const interceptor = interceptors.response.use((response) => released.then(() => response));

    return async () => {
        interceptors.response.eject(interceptor);
        release();
        await flushPromises();
    };
}

/** @private */
export function growlNotifications() {
    return Object.values(Shopware.Store.get('notification').growlNotifications);
}
