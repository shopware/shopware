import { mount, type VueWrapper } from '@vue/test-utils';
import type { ContentElementNode } from 'src/core/service/content-element.types';
import type { ContentSystemMappingCandidate } from 'src/core/service/api/content-system-mapping-candidate.api.service';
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

describe('module/sw-experience-studio/component/sw-experience-studio-sidebar-tree-node mapping tokens in the name', () => {
    let getStore: jest.SpyInstance;
    let wrapper: VueWrapper | null = null;

    beforeEach(() => {
        getStore = jest.spyOn(Shopware.Store, 'get').mockReturnValue({
            getByName: (name: string) => ELEMENT_TYPES[name] ?? null,
            getBySource: (source: string | null) => (source === null ? [] : (ITEM_CATALOGUES[source] ?? [])),
        } as never);
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        getStore.mockRestore();
    });

    function mountNode(element: ContentElementNode, mappingCandidates?: ContentSystemMappingCandidate[]): VueWrapper {
        // mt-tooltip looks its trigger up in the document once mounted.
        return mount(sidebarTreeNodeComponent, {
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
    }

    it('marks a mapping token and shows it as the readable label of the catalogue', () => {
        wrapper = mountNode(textElement('text', '<p>Buy the {{map:product.name}} today</p>'), [
            candidate('product.name', 'mapping.productName'),
        ]);

        expect(wrapper.get(NAME).text()).toBe('Buy the Product name today');
        expect(wrapper.findAll(MAPPING).map((mapping) => mapping.text())).toEqual(['Product name']);
    });

    it('reads the truncation tooltip of a nested element as plain text with readable labels', async () => {
        wrapper = mountNode(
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

    it.each([
        ['without a catalogue', undefined],
        ['for a path the catalogue does not describe', [candidate('category.name', 'mapping.productName')]],
    ])('falls back to the path %s', (_label, candidates) => {
        wrapper = mountNode(textElement('text', 'Hello {{ map:customer.firstName }}'), candidates);

        expect(wrapper.get(NAME).text()).toBe('Hello customer.firstName');
        expect(wrapper.get(MAPPING).text()).toBe('customer.firstName');
    });

    it('names an item token of a repeated slot from its item catalogue, like the text editor', () => {
        wrapper = mountNode(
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

    it('keeps the path of an item token outside any repeated slot and still marks it as an item token', () => {
        wrapper = mountNode(textElement('text', '{{map:item@product.name}}'), [
            candidate('product.name', 'mapping.productName'),
        ]);

        expect(wrapper.get(MAPPING).text()).toBe('Item: product.name');
    });

    it('renders a configured label from the catalogue as text, never as markup', () => {
        wrapper = mountNode(textElement('text', '{{map:product.name}}'), [
            candidate('product.name', 'mapping.productName', { 'en-GB': '<img src=x onerror=alert(1)>' }),
        ]);

        expect(wrapper.get(MAPPING).text()).toBe('<img src=x onerror=alert(1)>');
        expect(wrapper.find(`${NAME} img`).exists()).toBe(false);
    });

    it('names the type on the type icon only for a row whose label does not say it', () => {
        const ICON_BOX = '.sw-experience-studio-sidebar-tree-node__type-icon-box';
        wrapper = mountNode({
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
