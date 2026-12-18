import { mount, type VueWrapper } from '@vue/test-utils';
import type { ContentElementNode } from 'src/core/service/content-element.types';
import type { ContentSystemMappingCandidate } from 'src/core/service/api/content-system-mapping-candidate.api.service';
import { validToken } from '../../util/content-element-label.util.spec/server-tokens';
import sidebarTreeNodeComponent from './index';

const ELEMENT_TYPES: Record<string, Record<string, unknown>> = {
    'Sw:Box': { label: 'Box', slots: [{ name: 'content' }] },
    'Sw:Product:Slider': {
        label: 'Product slider',
        slots: [{ name: 'product-card', repeat: { over: 'products', as: 'product' } }],
    },
    'Sw:Text': {
        label: 'Text',
        slots: [],
        properties: { text: { type: 'string', translatable: false, inlineMappable: true, adminUI: null } },
        previewProperty: 'text',
    },
};

const ITEM_CATALOGUES: Record<string, ContentSystemMappingCandidate[]> = {
    product: [{ path: 'product.name', label: 'mapping.productName' } as ContentSystemMappingCandidate],
};

const NAME = '.sw-experience-studio-sidebar-tree-node__name';
const MAPPING = '.sw-experience-studio-sidebar-tree-node__mapping';

function candidate(path: string, label: string, labelTranslations?: Record<string, string>): ContentSystemMappingCandidate {
    return { path, label, labelTranslations } as ContentSystemMappingCandidate;
}

function textElement(id: string, text: string): ContentElementNode {
    return { id, component: 'Sw:Text', properties: { text } } as ContentElementNode;
}

/**
 * @behavior
 * @see https://github.com/shopware/shopware/pull/23932
 * @seeException Decided in this pull request: a raw mapping token in a row label tells an editor nothing,
 * so the label shows the readable name of the mapped field from the catalogue.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-sidebar-tree-node mapping tokens in the name', () => {
    let getStore: jest.SpyInstance;
    let getService: jest.SpyInstance;
    let wrapper: VueWrapper | null = null;

    beforeEach(() => {
        getStore = jest.spyOn(Shopware.Store, 'get').mockReturnValue({
            getByName: (name: string) => ELEMENT_TYPES[name] ?? null,
            getBySource: (source: string | null) => (source === null ? [] : (ITEM_CATALOGUES[source] ?? [])),
        } as never);
        getService = jest.spyOn(Shopware, 'Service').mockReturnValue({
            parseInlineMappingTokens: (text: string, revision: number) =>
                Promise.resolve({
                    revision,
                    tokens: (
                        [
                            ['{{map:product.name}}', 'product.name', 'root'],
                            ['{{ map:customer.firstName }}', 'customer.firstName', 'root'],
                            ['{{map:item@product.name}}', 'product.name', 'item'],
                            ['{{ map:item@product.name }}', 'product.name', 'item'],
                        ] as const
                    )
                        .filter(([match]) => text.includes(match))
                        .map(([match, path, scope]) => validToken(text, match, path, scope)),
                }),
        } as never);
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        getStore.mockRestore();
        getService.mockRestore();
    });

    async function mountNode(
        element: ContentElementNode,
        mappingCandidates?: ContentSystemMappingCandidate[],
    ): Promise<VueWrapper> {
        // mt-tooltip looks its trigger up in the document once mounted.
        const node = mount(sidebarTreeNodeComponent, {
            attachTo: document.body,
            props: { element, mappingCandidates },
            global: {
                provide: { acl: { can: () => true } },
                mocks: {
                    $te: (key: string) => key === 'mapping.productName',
                    $t: (key: string, params?: Record<string, string>) => {
                        if (key === 'sw-experience-studio.detail.elementSettings.mapping.itemLabel') {
                            return `Item: ${params?.label ?? ''}`;
                        }

                        return key === 'mapping.productName' ? 'Product name' : key;
                    },
                },
                stubs: { 'mt-icon': true },
            },
        }) as unknown as VueWrapper;
        // The server answers with the tokens of the text.
        await flushPromises();

        return node;
    }

    /** @behavior */
    it('marks a mapping token and shows it as the readable label of the catalogue', async () => {
        wrapper = await mountNode(textElement('text', '<p>Buy the {{map:product.name}} today</p>'), [
            candidate('product.name', 'mapping.productName'),
        ]);

        expect(wrapper.get(NAME).text()).toBe('Buy the Product name today');
        expect(wrapper.findAll(MAPPING).map((mapping) => mapping.text())).toEqual(['Product name']);
    });

    /** @characterization */
    it('reads the truncation tooltip of a nested element as plain text with readable labels', async () => {
        wrapper = await mountNode(
            {
                id: 'box',
                component: 'Sw:Box',
                properties: {},
                slots: { content: [textElement('text', '{{map:product.name}} deals')] },
            } as unknown as ContentElementNode,
            [candidate('product.name', 'mapping.productName')],
        );
        // `findComponent` would match the root node itself.
        const [child] = wrapper.findAllComponents({ name: 'sw-experience-studio-sidebar-tree-node' });
        const name = child.get(NAME);

        Object.defineProperty(name.element, 'scrollWidth', { value: 200 });
        await name.trigger('pointerenter');
        const tooltipId = child.get(NAME).attributes('aria-describedby');

        expect(document.getElementById(tooltipId ?? '')?.querySelector('.mt-tooltip__content')?.textContent).toBe(
            'Product name deals',
        );
        expect(child.get(MAPPING).text()).toBe('Product name');
    });

    /** @characterization */
    it.each([
        ['without a catalogue', undefined],
        ['for a path the catalogue does not describe', [candidate('category.name', 'mapping.productName')]],
    ])('falls back to the path %s', async (_label, candidates) => {
        wrapper = await mountNode(textElement('text', 'Hello {{ map:customer.firstName }}'), candidates);

        expect(wrapper.get(NAME).text()).toBe('Hello customer.firstName');
        expect(wrapper.get(MAPPING).text()).toBe('customer.firstName');
    });

    /** @behavior */
    it('names an item token of a repeated slot from its item catalogue, like the text editor', async () => {
        wrapper = await mountNode(
            {
                id: 'slider',
                component: 'Sw:Product:Slider',
                properties: {},
                slots: {
                    'product-card': [textElement('text', 'Buy {{ map:item@product.name }} now')],
                },
            } as unknown as ContentElementNode,
            [candidate('category.name', 'mapping.categoryName')],
        );
        // `findComponent` would match the root node itself.
        const textNode = wrapper.findAllComponents({ name: 'sw-experience-studio-sidebar-tree-node' }).at(-1);

        expect(textNode?.get(NAME).text()).toBe('Buy Item: Product name now');
        expect(textNode?.get(MAPPING).text()).toBe('Item: Product name');
    });

    /** @behavior */
    it('keeps the path of an item token outside any repeated slot and still marks it as an item token', async () => {
        wrapper = await mountNode(textElement('text', '{{map:item@product.name}}'), [
            candidate('product.name', 'mapping.productName'),
        ]);

        expect(wrapper.get(MAPPING).text()).toBe('Item: product.name');
    });

    /** @characterization */
    it('renders a configured label from the catalogue as text, never as markup', async () => {
        wrapper = await mountNode(textElement('text', '{{map:product.name}}'), [
            candidate('product.name', 'mapping.productName', { 'en-GB': '<img src=x onerror=alert(1)>' }),
        ]);

        expect(wrapper.get(MAPPING).text()).toBe('<img src=x onerror=alert(1)>');
        expect(wrapper.find(`${NAME} img`).exists()).toBe(false);
    });

    /** @characterization */
    it('names the type on the type icon only for a row whose label does not say it', async () => {
        const ICON_BOX = '.sw-experience-studio-sidebar-tree-node__type-icon-box';
        wrapper = await mountNode({
            id: 'box',
            component: 'Sw:Box',
            properties: {},
            slots: { content: [textElement('text', 'Winter sale')] },
        } as unknown as ContentElementNode);
        const [boxIcon, textIcon] = wrapper.findAll(ICON_BOX);

        expect(boxIcon.attributes('role')).toBeUndefined();
        expect(boxIcon.attributes('aria-label')).toBeUndefined();
        expect(textIcon.attributes('role')).toBe('img');
        expect(textIcon.attributes('aria-label')).toBe('Text');
    });
});
