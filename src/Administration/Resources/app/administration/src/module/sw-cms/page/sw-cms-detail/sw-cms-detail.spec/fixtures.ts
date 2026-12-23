/**
 * @sw-package discovery
 *
 * Opens the layout editor for the split sw-cms-detail specs. Its stage renders the real sections, blocks and
 * text elements, and the real data resolver prepares the layout, as in the Administration.
 */
import { mount } from '@vue/test-utils';
import { h } from 'vue';
import { createMemoryHistory, createRouter, RouterView } from 'vue-router';
import Entity from 'src/core/data/entity.data';
import EntityCollection from 'src/core/data/entity-collection.data';
import 'src/module/sw-cms/service/cms.service';
import 'src/module/sw-cms/service/cmsDataResolver.service';
import 'src/module/sw-cms/mixin/sw-cms-state.mixin';
import 'src/module/sw-cms/mixin/sw-cms-element.mixin';
import 'src/module/sw-cms/elements/text';
import 'src/module/sw-cms/blocks/text/text';

type LayoutEntityName = 'cms_page' | 'cms_section' | 'cms_block' | 'cms_slot';

const entity = <Name extends LayoutEntityName>(name: Name, data: { id: string } & Record<string, unknown>) =>
    new Entity(data.id, name, data as unknown as EntitySchema.Entities[Name]);

const collection = <Name extends LayoutEntityName>(name: Name, data: { id: string } & Record<string, unknown>) =>
    new EntityCollection('', name, Shopware.Context.api, null, [entity(name, data)]);

/**
 * Layout `layout-id` as the repository returns it: one text element in one block of one section. The stored
 * element config holds only the text, none of the element's other default keys. With `inherited`, the layout
 * is shown in a language without its own element config, so the element uses the default language's.
 *
 * @private
 */
export function storedLayout({
    text = 'Summer sale',
    versionId = Shopware.Context.api.liveVersionId,
    inherited = false,
} = {}) {
    const config = { content: { source: 'static', value: text } };
    const slot = { id: 'slot-id', type: 'text', slot: 'content', config: inherited ? null : config, translated: { config } };
    const block = { id: 'block-id', type: 'text', slots: collection('cms_slot', slot) };
    const section = { id: 'section-id', blocks: collection('cms_block', block) };
    const sections = collection('cms_section', section);

    return entity('cms_page', { id: 'layout-id', name: 'Summer', type: 'landingpage', versionId, sections });
}

/**
 * The growl notifications the Administration shows.
 *
 * @private
 */
export function notifications() {
    return Object.values(Shopware.Store.get('notification').growlNotifications);
}

/**
 * Opens layout `layout-id` in the editor, which loads it with `getLayout`, and returns the router.
 *
 * @private
 */
export async function openLayoutEditor(getLayout: () => Promise<unknown>) {
    Shopware.Store.get('cmsPage').$reset();
    Shopware.Store.get('notification').clearGrowlNotificationsForCurrentUser();

    const router = createRouter({
        history: createMemoryHistory(),
        routes: [
            { name: 'sw.cms.index', path: '/cms', component: { render: () => h('div') } },
            {
                name: 'sw.cms.detail',
                path: '/cms/detail/:id',
                component: await wrapTestComponent('sw-cms-detail', { sync: true }),
            },
        ],
    });
    await router.push({ name: 'sw.cms.detail', params: { id: 'layout-id' } });

    mount(
        { render: () => h(RouterView) },
        {
            global: {
                plugins: [router],
                // Replace the global router mocks
                mocks: { $route: { params: { id: 'layout-id' } }, $router: router },
                stubs: {
                    'sw-page': { template: '<div><slot name="content"></slot></div>' },
                    'sw-cms-section': await wrapTestComponent('sw-cms-section', { sync: true }),
                    'sw-cms-block': await wrapTestComponent('sw-cms-block', { sync: true }),
                    'sw-cms-block-text': await wrapTestComponent('sw-cms-block-text', { sync: true }),
                    'sw-cms-slot': await wrapTestComponent('sw-cms-slot', { sync: true }),
                    'sw-cms-el-text': await wrapTestComponent('sw-cms-el-text', { sync: true }),
                    // The text editors need DOM APIs that jsdom lacks.
                    'sw-text-editor': true,
                    'mt-text-editor': true,
                },
                provide: {
                    repositoryFactory: { create: () => ({ get: getLayout }) },
                    cmsService: Shopware.Service('cmsService'),
                    cmsDataResolverService: Shopware.Service('cmsDataResolverService' as keyof ServiceContainer) as unknown,
                    cmsElementFavorites: { isFavorite: () => false },
                    mediaDefaultFolderService: { getDefaultFolderId: () => Promise.resolve('folder-id') },
                    cmsPageTypeService: { getType: () => ({}) },
                    systemConfigApiService: {},
                    entityFactory: {},
                    entityHydrator: {},
                    loginService: {},
                    appCmsService: {},
                },
            },
        },
    );
    await flushPromises();

    return router;
}
