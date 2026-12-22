import { DOMWrapper, mount, RouterLinkStub, type VueWrapper } from '@vue/test-utils';
import { reactive, type Component, type ComponentPublicInstance, type Directive } from 'vue';
import type { NavigationGuardNext, RouteLocationNormalized } from 'vue-router';
import detailComponent from '../../sw-experience-studio-detail';
import {
    createInMemoryRepositoryFactory,
    type Row,
    type Tables,
} from '../../../util/default-preview-entity.util.spec/in-memory-repository-factory';
import '../../../store/experience-studio-workspace.store';

const STOREFRONT = '8a243080f92e4c719546314b577cf82b';

/** @private @sw-package discovery */
export const german = 'a'.repeat(32);
/** @private @sw-package discovery */
export const english = Shopware.Defaults.systemLanguageId;

function salesChannel(id: string, name: string, typeId = STOREFRONT): Row {
    return {
        id,
        name,
        typeId,
        languageId: german,
        navigationCategoryId: `home-${id}`,
        languages: [
            { id: german, name: 'German', active: true, parentId: null },
            { id: english, name: 'English', active: true, parentId: null },
        ],
    };
}

/** @private @sw-package discovery */
export function layoutRow(id: string, name: string, rootSource: string, headlineText: unknown = name): Row {
    return {
        id,
        name,
        rootSource,
        version: '1.0.0',
        layout: [
            { id: 'headline', component: 'Sw:Content:Text', properties: { text: headlineText } },
            { id: 'button', component: 'Sw:Content:Button', properties: { text: 'Shop now' } },
        ],
    };
}

/**
 * The shop of the examples of the single layout editor: two sales channels with a Storefront, the page "Summer sale"
 * and the product template "Product Detail Wide" with the products "Brush" and "Easel".
 *
 * @private
 * @sw-package discovery
 */
export function createShop(tables: Tables = {}): Tables {
    return {
        sales_channel: [
            salesChannel('channel-headless', 'A headless channel', 'f183ee5650cf4bdb8a774337575067a6'),
            salesChannel('channel-de', 'Madame Pinsel DE'),
            salesChannel('channel-at', 'Madame Pinsel AT'),
        ],
        content_layout: [
            layoutRow('summer-sale', 'Summer sale', 'landing_page'),
            layoutRow('inspiration', 'Inspiration', 'landing_page'),
            layoutRow('product-detail-wide', 'Product Detail Wide', 'product'),
        ],
        landing_page: [
            { id: 'summer-sale-page', name: 'Summer sale', salesChannels: [{ id: 'channel-at' }, { id: 'channel-de' }] },
        ],
        landing_page_content_layout: [
            { id: 'summer', landingPageId: 'summer-sale-page', salesChannelId: null, contentLayoutId: 'summer-sale' },
        ],
        product: [
            { id: 'easel', name: 'Easel', active: true, visibilities: [{ salesChannelId: 'channel-at' }] },
            { id: 'brush', name: 'Brush', active: true, visibilities: [{ salesChannelId: 'channel-at' }] },
            { id: 'apron', name: 'Apron', active: true, visibilities: [{ salesChannelId: 'channel-at' }] },
        ],
        product_content_layout: [
            { id: 'easel-wide', productId: 'easel', salesChannelId: null, contentLayoutId: 'product-detail-wide' },
            { id: 'brush-wide', productId: 'brush', salesChannelId: null, contentLayoutId: 'product-detail-wide' },
        ],
        ...tables,
    };
}

/** Names the item in its header, as the structure does. */
const structureStub = {
    name: 'test-structure',
    props: ['layout', 'selectedElementId', 'showBackButton'],
    emits: ['select-element', 'back'],
    template: `
        <div class="test-structure">
            <h3 class="test-structure__title">{{ layout?.name }}</h3>
            <button
                v-for="element in layout?.layout ?? []"
                :key="element.id"
                class="test-structure__element"
                :data-element-id="element.id"
                :aria-current="element.id === selectedElementId ? 'true' : undefined"
                @click="$emit('select-element', element.id)"
            >{{ element.id }}</button>
        </div>`,
};

/** Shows the headline in the language of the preview, as the Storefront does. */
const previewStub = {
    name: 'test-preview',
    props: [
        'layout',
        'viewport',
        'salesChannelId',
        'entityType',
        'entityId',
        'languageId',
        'isEntityPending',
    ],
    emits: ['select-element'],
    data: () => ({ markedElementId: null as string | null }),
    methods: {
        text(element: { properties?: { text?: unknown } }, languageId: string): string {
            const value = element.properties?.text;
            const text: unknown = value !== null && typeof value === 'object' ? Reflect.get(value, languageId) : value;

            return typeof text === 'string' ? text : '';
        },
        scrollToElement(this: { markedElementId: string | null }, elementId: string): void {
            this.markedElementId = elementId;
        },
    },
    template: `
        <div class="test-preview" :data-marked="markedElementId ?? undefined">
            <button
                v-for="element in layout.layout"
                :key="element.id"
                class="test-preview__element"
                :data-element-id="element.id"
                @click="$emit('select-element', element.id)"
            >{{ text(element, languageId) }}</button>
        </div>`,
};

const elementSettingsStub = {
    name: 'test-element-settings',
    props: [
        'layout',
        'selectedElementId',
        'allowEdit',
        'languageId',
    ],
    emits: ['update-properties'],
    template: `
        <div class="test-element-settings">
            <input
                v-if="selectedElementId"
                class="test-element-settings__text"
                :aria-label="selectedElementId"
                :disabled="!allowEdit"
                @change="$emit('update-properties', { elementId: selectedElementId, propertyKey: 'text', value: $event.target.value })"
            />
            <p v-else class="test-element-settings__empty">sw-experience-studio.detail.elementSettings.emptyState</p>
        </div>`,
};

/** @private @sw-package discovery */
export type SingleEditorOptions = {
    /** The canvas of a workspace, to compare with it. */
    component?: 'sw-experience-studio-single-editor' | 'sw-experience-studio-detail';
    id?: string | null;
    role?: 'viewer' | 'editor';
    tables?: Tables;
    stubs?: Record<string, unknown>;
    /** Stand-ins for directives, such as a tooltip that tells on which side it opens. */
    directives?: Record<string, Directive>;
};

/**
 * Mounts the single editor with the editor page that it extends, the layout of the single editor, its toolbar and
 * the shared preview tools. The structure, the preview and the settings are stand-ins.
 *
 * @private
 * @sw-package discovery
 */
export async function createSingleEditor(options: SingleEditorOptions = {}) {
    const tables = options.tables ?? createShop();
    const repositoryFactory = createInMemoryRepositoryFactory(tables);
    const component = options.component ?? 'sw-experience-studio-single-editor';
    const route = reactive({
        name: component === 'sw-experience-studio-detail' ? 'sw.experience.studio.editor' : 'sw.experience.studio.detail',
        params: (options.id ? { id: options.id } : {}) as Record<string, string>,
        query: {},
        fullPath: `/sw/experience/studio/detail/${options.id ?? ''}`,
    });
    const router = {
        replace: jest.fn((location: { params: Record<string, string> }) => {
            route.params = { ...location.params };
            return Promise.resolve();
        }),
        push: jest.fn(() => Promise.resolve()),
        resolve: jest.fn(() => ({ href: '/preview' })),
    };
    const write = jest.fn((rows: Array<{ id: string; layout: unknown; fields: Record<string, unknown> }>) => {
        rows.forEach((row) => {
            const stored = tables.content_layout?.find((item) => item.id === row.id);
            Object.assign(stored ?? {}, row.fields, { layout: Shopware.Utils.object.cloneDeep(row.layout) });
        });

        return Promise.resolve(Object.fromEntries(rows.map((row) => [row.id, 'revision'])));
    });
    const notifications = { success: jest.fn(), error: jest.fn(), warning: jest.fn() };
    const role = options.role ?? 'editor';
    jest.spyOn(Shopware.Store.get('adminMenu'), 'collapseSidebar').mockImplementation(() => {});

    const singleEditor = (await wrapTestComponent(component, { sync: true })) as Component & {
        methods: Record<string, unknown>;
    };
    const wrapper = mount(
        {
            ...singleEditor,
            methods: {
                ...singleEditor.methods,
                loadElementTypes: jest.fn(),
                loadStyleOptions: jest.fn(),
                loadLayoutPresets: jest.fn(),
                loadMappingCandidates: jest.fn(),
                diagnoseLayout: jest.fn(() => Promise.resolve()),
                scheduleDiagnoseLayout: jest.fn(),
                entityTypeService: () => ({
                    getEntityTypes: () =>
                        Promise.resolve([
                            'product',
                            'category',
                            'landing_page',
                        ]),
                }),
                createNotificationSuccess: notifications.success,
                createNotificationError: notifications.error,
                createNotificationWarning: notifications.warning,
            },
        } as Component,
        {
            attachTo: document.body,
            global: {
                directives: options.directives ?? {},
                provide: {
                    acl: {
                        can: (privilege: string) =>
                            privilege === 'experience_studio.viewer' ||
                            (role === 'editor' && privilege === 'experience_studio.editor'),
                    },
                    repositoryFactory,
                    contentSystemLayoutWriteService: {
                        write,
                        liveRevisionIds: (ids: string[]) =>
                            Promise.resolve(Object.fromEntries(ids.map((id) => [id, 'revision']))),
                    },
                },
                mocks: {
                    $route: route,
                    $router: router,
                    $t: (key: string, values?: Record<string, unknown>) =>
                        values ? `${key} ${JSON.stringify(values)}` : key,
                },
                stubs: {
                    'sw-page': { template: '<div class="sw-page"><slot name="content" /></div>' },
                    'router-link': RouterLinkStub,
                    'sw-experience-studio-shell': await wrapTestComponent('sw-experience-studio-shell', { sync: true }),
                    // Async, as the Administration loads it: the toolbar renders after the page is mounted.
                    'sw-experience-studio-toolbar': await wrapTestComponent('sw-experience-studio-toolbar'),
                    'sw-experience-studio-settings-panel': await wrapTestComponent('sw-experience-studio-settings-panel', {
                        sync: true,
                    }),
                    'sw-experience-studio-panel-resizer': await wrapTestComponent('sw-experience-studio-panel-resizer', {
                        sync: true,
                    }),
                    'sw-experience-studio-single-frame': await wrapTestComponent('sw-experience-studio-single-frame', {
                        sync: true,
                    }),
                    'sw-experience-studio-frame-toolbar': await wrapTestComponent('sw-experience-studio-frame-toolbar', {
                        sync: true,
                    }),
                    'sw-experience-studio-frame-menu': await wrapTestComponent('sw-experience-studio-frame-menu', {
                        sync: true,
                    }),
                    'sw-experience-studio-viewport-switch': await wrapTestComponent('sw-experience-studio-viewport-switch', {
                        sync: true,
                    }),
                    'sw-experience-studio-icon-button': await wrapTestComponent('sw-experience-studio-icon-button', {
                        sync: true,
                    }),
                    'sw-experience-studio-canvas': true,
                    'sw-experience-studio-workspace-switcher': true,
                    'sw-experience-studio-workspace-picker': true,
                    'sw-experience-studio-sidebar-tree': structureStub,
                    'sw-experience-studio-preview': previewStub,
                    'sw-experience-studio-element-settings': elementSettingsStub,
                    'sw-experience-studio-translation-settings': {
                        name: 'test-translations',
                        props: ['fields', 'languageId', 'allowEdit'],
                        template: '<div class="test-translations" />',
                    },
                    'sw-experience-studio-layout-picker': {
                        name: 'test-layout-picker',
                        emits: ['select', 'close'],
                        template: '<div class="test-layout-picker" />',
                    },
                    'sw-experience-studio-element-picker': true,
                    'sw-experience-studio-assignment-modal': true,
                    'sw-experience-studio-create-wizard': true,
                    'sw-entity-single-select': {
                        name: 'test-entity-select',
                        props: [
                            'entity',
                            'value',
                            'context',
                            'disabled',
                        ],
                        emits: ['update:value'],
                        template: '<div class="test-entity-select" :data-entity="entity" :data-value="value" />',
                    },
                    'mt-select': {
                        name: 'test-select',
                        props: [
                            'modelValue',
                            'options',
                            'label',
                            'disabled',
                        ],
                        emits: ['update:modelValue'],
                        template: '<div class="test-select" :data-label="label" :data-value="modelValue" />',
                    },
                    'sw-modal': {
                        props: ['title'],
                        template: '<div class="test-dialog"><slot /><slot name="modal-footer" /></div>',
                    },
                    'mt-loader': true,
                    ...options.stubs,
                },
            },
        },
    );
    await flushPromises();

    return { wrapper, route, router, tables, write, notifications, repositoryFactory };
}

/** @private @sw-package discovery */
export type SingleEditor = Awaited<ReturnType<typeof createSingleEditor>>;

/** @private @sw-package discovery */
export function preview(editor: SingleEditor) {
    return editor.wrapper.getComponent<ComponentPublicInstance<Record<string, unknown>>>({ name: 'test-preview' });
}

/** @private @sw-package discovery */
export function headline(editor: SingleEditor): string {
    return preview(editor).get('[data-element-id="headline"]').text();
}

/** @private @sw-package discovery */
export function button(wrapper: VueWrapper, text: string) {
    const found = wrapper.findAll('button').find((item) => item.text() === text);

    if (!found) {
        throw new Error(`No button "${text}"`);
    }

    return found;
}

/** @private @sw-package discovery */
export async function changeHeadline(editor: SingleEditor, text: string): Promise<void> {
    await preview(editor).get('[data-element-id="headline"]').trigger('click');
    const field = editor.wrapper.get<HTMLInputElement>('.test-element-settings__text');
    field.element.value = text;
    await field.trigger('change');
    await flushPromises();
}

/**
 * Lets a part of the editor tell the editor what the merchant did, such as a select or a dialog.
 *
 * @private
 * @sw-package discovery
 */
export async function emitFrom(editor: SingleEditor, selector: string, event: string, ...values: unknown[]): Promise<void> {
    editor.wrapper.getComponent<ComponentPublicInstance>(selector).vm.$emit(event, ...values);
    await flushPromises();
}

/** @private @sw-package discovery */
export async function selectViewport(editor: SingleEditor, viewport: 'Mobile' | 'Tablet' | 'Desktop'): Promise<void> {
    await editor.wrapper.get(`[aria-label="sw-experience-studio.detail.toolbar.viewport${viewport}"]`).trigger('click');
    await flushPromises();
}

/** @private @sw-package discovery */
export async function openReview(editor: SingleEditor): Promise<DOMWrapper<HTMLElement>> {
    await editor.wrapper.get('.sw-experience-studio-toolbar__review-trigger').trigger('click');
    await flushPromises();
    const panel = document.body.querySelector<HTMLElement>('.sw-experience-studio-toolbar__review-panel');

    if (!panel) {
        throw new Error('The review of the changes is not open');
    }

    return new DOMWrapper(panel);
}

/**
 * Leaves the single editor like the router does: through the leave guard of the editor page.
 *
 * @private
 * @sw-package discovery
 */
export function leave(editor: SingleEditor, to: Partial<RouteLocationNormalized>): Promise<unknown> {
    const guard = (
        detailComponent as unknown as {
            beforeRouteLeave: (
                to: RouteLocationNormalized,
                from: RouteLocationNormalized,
                next: NavigationGuardNext,
            ) => void;
        }
    ).beforeRouteLeave;

    return new Promise((resolve) => {
        guard.call(
            editor.wrapper.vm,
            to as RouteLocationNormalized,
            editor.route as unknown as RouteLocationNormalized,
            resolve as NavigationGuardNext,
        );
    });
}

/**
 * Follows a link or an entry of the main toolbar to an item of the single editor, like the router does: through the
 * update guard of the editor page.
 *
 * @private
 * @sw-package discovery
 */
export async function follow(editor: SingleEditor, id: string | null): Promise<boolean> {
    const guard = (
        detailComponent as unknown as {
            beforeRouteUpdate: (to: RouteLocationNormalized) => boolean | Promise<boolean>;
        }
    ).beforeRouteUpdate;
    const params: Record<string, string> = id ? { id } : {};
    const mayGo = await guard.call(editor.wrapper.vm, {
        name: 'sw.experience.studio.detail',
        params,
        fullPath: `/sw/experience/studio/detail/${id ?? ''}`,
    } as unknown as RouteLocationNormalized);

    if (mayGo) {
        editor.route.params = params;
    }
    await flushPromises();

    return mayGo;
}
