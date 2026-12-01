import { mount, type VueWrapper } from '@vue/test-utils';
import type { Component } from 'vue';
import type { ContentSystemMappingCandidate } from 'src/core/service/api/content-system-mapping-candidate.api.service';
import inlineTextFieldComponent from './index';

type TextEditor = {
    commands: {
        setTextSelection: (position: number) => boolean;
        insertContent: (text: string) => boolean;
    };
};

type InsertButton = {
    disabled: (editor: TextEditor, globalDisabled: boolean) => boolean;
    action: (editor: TextEditor) => void;
};

const ITEM_LABEL_KEY = 'sw-experience-studio.detail.elementSettings.mapping.itemLabel';

const candidate = (path: string, label: string): ContentSystemMappingCandidate => ({
    path,
    source: { type: 'root', id: path.split('.')[0], path: path.split('.').slice(1).join('.') },
    label,
    description: '',
    group: 'basic',
    valueType: 'string',
    compatibleTypes: ['string'],
    inlineMappable: true,
    canonicalToken: `{{map:${path}}}`,
    canonicalItemToken: `{{map:item@${path}}}`,
    contextType: 'single',
});

const CATEGORY_NAME = candidate('category.name', 'mapping.categoryName');
const PRODUCT_NAME = candidate('product.name', 'mapping.productName');
const LABELS: Record<string, string> = {
    'mapping.categoryName': 'Category name',
    'mapping.productName': 'Product name',
};

describe('Experience Studio inline item tokens', () => {
    const value = '<p>{{map:category.name}}: {{map:item@product.name}}</p>';
    let wrapper: ReturnType<typeof mount> | null = null;

    beforeEach(() => {
        jest.useFakeTimers();
        const parseInlineMappingTokens = jest.fn((text: string, revision: number) =>
            Promise.resolve({
                revision,
                tokens: [
                    {
                        path: 'category.name',
                        scope: 'root',
                        match: '{{map:category.name}}',
                        canonicalToken: '{{map:category.name}}',
                        offset: text.indexOf('{{map:category.name}}'),
                        insideMarkup: false,
                        malformed: false,
                    },
                    {
                        path: 'product.name',
                        scope: 'item',
                        match: '{{map:item@product.name}}',
                        canonicalToken: '{{map:item@product.name}}',
                        offset: text.indexOf('{{map:item@product.name}}'),
                        insideMarkup: false,
                        malformed: false,
                    },
                ].filter((token) => token.offset !== -1),
            }),
        );
        jest.spyOn(Shopware, 'Service').mockReturnValue({ parseInlineMappingTokens } as never);
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        jest.clearAllTimers();
        jest.useRealTimers();
        jest.restoreAllMocks();
    });

    const mountField = async (props: Record<string, unknown>) => {
        wrapper = mount(inlineTextFieldComponent as Component, {
            props: { value, ...props },
            global: {
                stubs: {
                    'sw-text-editor-toolbar-button-link': true,
                    'sw-experience-studio-mapping-modal': {
                        name: 'sw-experience-studio-mapping-modal',
                        props: ['candidates', 'itemCandidates', 'propertyTitle'],
                        emits: ['select', 'close'],
                        template: '<div />',
                    },
                },
                mocks: {
                    $te: (key: string) => key in LABELS,
                    $t: (key: string, params?: { label?: string }) =>
                        key === ITEM_LABEL_KEY ? `Current item: ${params?.label}` : (LABELS[key] ?? key),
                },
            },
        });
        await flushPromises();

        return wrapper;
    };

    const editor = (): TextEditor =>
        wrapper!.findComponent({ name: 'mt-text-editor-toolbar' }).props('editor') as TextEditor;

    const insertButton = (): InsertButton =>
        (wrapper!.findComponent({ name: 'mt-text-editor' }).props('customButtons') as InsertButton[])[0];

    const latestValue = (): string => {
        const values = wrapper!.emitted('update:value')!;

        return values[values.length - 1][0] as string;
    };

    it('labels an item chip from the item catalogue as the current item and a root chip from the root catalogue', async () => {
        await mountField({ candidates: [CATEGORY_NAME], itemCandidates: [PRODUCT_NAME] });

        expect(wrapper!.findAll('.sw-experience-studio-mapping-token').map((chip) => chip.text())).toEqual([
            'Category name',
            'Current item: Product name',
        ]);
        expect(wrapper!.find('.mt-text-editor__gate').exists()).toBe(false);
    });

    it('shows the technical path of an item chip the item catalogue does not describe', async () => {
        await mountField({ candidates: [CATEGORY_NAME], itemCandidates: [] });

        expect(wrapper!.findAll('.sw-experience-studio-mapping-token').map((chip) => chip.text())).toEqual([
            'Category name',
            'Current item: product.name',
        ]);
    });

    it('keeps the scope of each chip when the author edits around them', async () => {
        await mountField({ candidates: [CATEGORY_NAME], itemCandidates: [PRODUCT_NAME] });

        editor().commands.insertContent(' more');
        await flushPromises();

        expect(latestValue()).toContain('{{map:category.name}}: {{map:item@product.name}}');
        expect(latestValue()).toContain(' more');
    });

    it('inserts an item candidate picked in the dialog as an item token', async () => {
        await mountField({ candidates: [CATEGORY_NAME], itemCandidates: [PRODUCT_NAME] });

        insertButton().action(editor());
        await flushPromises();
        const modal: VueWrapper = wrapper!.findComponent({ name: 'sw-experience-studio-mapping-modal' });
        expect(modal.props()).toMatchObject({ itemCandidates: [PRODUCT_NAME] });

        modal.vm.$emit('select', PRODUCT_NAME, 'item');
        await flushPromises();

        expect(latestValue().match(/\{\{map:item@product\.name\}\}/g)).toHaveLength(2);
        expect(latestValue()).not.toContain('{{map:product.name}}');
    });

    it('offers the insert action when only the item catalogue has candidates', async () => {
        await mountField({ candidates: [], itemCandidates: [PRODUCT_NAME] });

        expect(insertButton().disabled(editor(), false)).toBe(false);

        await wrapper!.setProps({ itemCandidates: [] });

        expect(insertButton().disabled(editor(), false)).toBe(true);
    });
});
