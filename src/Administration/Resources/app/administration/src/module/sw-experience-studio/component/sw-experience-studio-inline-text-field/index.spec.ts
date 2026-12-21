import type { ContentSystemMappingCandidate } from 'src/core/service/api/content-system-mapping-candidate.api.service';
import { getMappingTokenKey } from '../../util/inline-mapping.util';
import inlineTextFieldComponent from './index';

type ComponentInternals = {
    methods: Record<string, (...args: unknown[]) => unknown>;
    watch: Record<string, (...args: unknown[]) => unknown>;
    computed: Record<string, (...args: unknown[]) => unknown>;
};

const { methods, watch, computed } = inlineTextFieldComponent as unknown as ComponentInternals;

const candidate = (path: string, valueType = 'string'): ContentSystemMappingCandidate =>
    ({
        path,
        source: { type: 'root', id: path.split('.')[0], path: path.split('.').slice(1).join('.') },
        label: `label.${path}`,
        description: '',
        group: 'basic',
        valueType,
        compatibleTypes: [valueType],
        inlineMappable: [
            'string',
            'integer',
            'number',
            'boolean',
        ].includes(valueType),
        canonicalToken: `{{map:${path}}}`,
        canonicalItemToken: `{{map:item@${path}}}`,
        contextType: 'single',
    }) as ContentSystemMappingCandidate;

const createVm = (value: string, candidates = [candidate('product.name')]) => {
    const vm = {
        value,
        candidates,
        itemCandidates: [] as ContentSystemMappingCandidate[],
        disabled: false,
        isEditorReady: true,
        editorHtml: '',
        hasAddedParagraph: false,
        lastEmittedValue: null as string | null,
        parseRevision: 0,
        parseTimeoutId: null as number | null,
        parsedTokens: [] as {
            path: string;
            scope: 'root' | 'item';
            match: string;
            canonicalToken: string | null;
            offset: number;
            insideMarkup: boolean;
            malformed: boolean;
        }[],
        isMappingModalOpen: false,
        activeEditor: null as unknown,
        emitted: [] as string[],
        $emit(_event: string, payload: string) {
            this.emitted.push(payload);
        },
        toEditorHtml(next: string) {
            return methods.toEditorHtml.call(this, next);
        },
        refreshEditorValue(next: string, updateEditorMarkup = true) {
            return methods.refreshEditorValue.call(this, next, updateEditorMarkup);
        },
        scheduleEditorValueParse(next: string) {
            methods.scheduleEditorValueParse.call(this, next);
        },
        onCloseMappingModal() {
            methods.onCloseMappingModal.call(this);
        },
    };

    Object.defineProperty(vm, 'knownTokenTexts', {
        get: () => computed.knownTokenTexts.call(vm),
    });

    vm.editorHtml = vm.toEditorHtml(value) as string;

    return vm;
};

describe('module/sw-experience-studio/component/sw-experience-studio-inline-text-field', () => {
    afterEach(() => {
        jest.clearAllTimers();
        jest.useRealTimers();
    });
    it('does not recognize a malformed server token as a chip or a canonical token', () => {
        const vm = createVm('{{map:product}}', []);
        vm.parsedTokens = [
            {
                path: 'product',
                scope: 'root',
                match: '{{map:product}}',
                canonicalToken: null,
                offset: 0,
                insideMarkup: false,
                malformed: true,
            },
        ];

        expect((computed.knownTokenTexts.call(vm) as Map<string, string>).has(getMappingTokenKey('root', 'product'))).toBe(
            false,
        );
        expect(vm.toEditorHtml(vm.value)).toBe('<p>{{map:product}}</p>');
    });

    it('keeps a pathless catalogue source as literal text when it has no canonical token', () => {
        const pathlessCandidate: ContentSystemMappingCandidate = {
            ...candidate('product.name'),
            path: 'context:example',
            source: { type: 'context', id: 'example' },
            inlineMappable: false,
            canonicalToken: null,
            canonicalItemToken: null,
        };
        const vm = createVm('{{map:context:example}}', [pathlessCandidate]);

        expect(
            (computed.knownTokenTexts.call(vm) as Map<string, string>).has(
                getMappingTokenKey('root', pathlessCandidate.path),
            ),
        ).toBe(false);
        expect(vm.editorHtml).toBe('<p>{{map:context:example}}</p>');
    });

    it('emits the token form when the editor changes', () => {
        const vm = createVm('<p>{{map:product.name}}</p>');

        methods.onUpdateEditorHtml.call(vm, '<p><span data-sw-map="product.name" class="chip">Product name</span>!</p>');

        expect(vm.emitted).toEqual(['<p>{{map:product.name}}!</p>']);
    });

    /**
     * `mt-text-editor` answers any difference between `modelValue` and `editor.getHTML()` with `setContent()`, which
     * resets the caret. The chip renders with a label the token form does not carry, so re-deriving the markup from
     * the emitted tokens would differ every time and move the caret to the start after every keystroke.
     */
    it('keeps the editor markup verbatim so the editor is never reset mid-edit', () => {
        const vm = createVm('<p>{{map:product.name}}</p>');
        const produced = '<p><span data-sw-map="product.name" class="chip">Product name</span>!</p>';

        methods.onUpdateEditorHtml.call(vm, produced);
        expect(vm.editorHtml).toBe(produced);

        watch.value.call(vm, vm.emitted[0]);
        expect(vm.editorHtml).toBe(produced);
    });

    it('refreshes spans after a local edit without replacing the editor markup', async () => {
        const parsedToken = {
            path: 'customFields.privateLabel',
            scope: 'root' as const,
            match: '{{map:customFields.privateLabel}}',
            canonicalToken: '{{map:customFields.privateLabel}}',
            offset: 0,
            insideMarkup: false,
            malformed: false,
        };
        const parseInlineMappingTokens = jest.fn((_text: string, revision: number) =>
            Promise.resolve({ revision, tokens: [parsedToken] }),
        );
        jest.spyOn(Shopware, 'Service').mockReturnValue({ parseInlineMappingTokens } as never);

        const editorHtml = '<p><span data-sw-map="customFields.privateLabel">customFields.privateLabel</span>!</p>';
        const vm = {
            value: '{{map:customFields.privateLabel}}!',
            parsedTokens: [],
            parseRevision: 0,
            parseTimeoutId: null as number | null,
            candidates: [],
            knownTokenTexts: new Map([
                [
                    getMappingTokenKey('root', parsedToken.path),
                    parsedToken.canonicalToken,
                ],
            ]),
            toEditorHtml: () => '<p>Replacement markup that must not be applied</p>',
            editorHtml: '',
            lastEmittedValue: null as string | null,
            isEditorReady: true,
            emitted: [] as string[],
            $emit(_event: string, payload: string) {
                this.emitted.push(payload);
            },
            refreshEditorValue(value: string, updateEditorMarkup = true, requestRevision?: number) {
                return methods.refreshEditorValue.call(this, value, updateEditorMarkup, requestRevision);
            },
            scheduleEditorValueParse(value: string) {
                methods.scheduleEditorValueParse.call(this, value);
            },
        };

        jest.useFakeTimers();
        methods.onUpdateEditorHtml.call(vm, editorHtml);

        expect(parseInlineMappingTokens).not.toHaveBeenCalled();
        jest.advanceTimersByTime(800);
        await flushPromises();

        expect(parseInlineMappingTokens).toHaveBeenCalledWith(
            '<p>{{map:customFields.privateLabel}}!</p>',
            expect.any(Number),
        );
        expect(vm.parsedTokens).toEqual([parsedToken]);
        expect(vm.editorHtml).toBe(editorHtml);
        expect(vm.emitted).toEqual(['<p>{{map:customFields.privateLabel}}!</p>']);
    });

    it('parses only the last local edit after the debounce window', async () => {
        jest.useFakeTimers();
        const parseInlineMappingTokens = jest.fn((_text: string, revision: number) =>
            Promise.resolve({ revision, tokens: [] }),
        );
        jest.spyOn(Shopware, 'Service').mockReturnValue({ parseInlineMappingTokens } as never);
        const vm = {
            parseRevision: 0,
            parseTimeoutId: null as number | null,
            refreshEditorValue(value: string, updateEditorMarkup = true, requestRevision?: number) {
                return methods.refreshEditorValue.call(this, value, updateEditorMarkup, requestRevision);
            },
        };

        methods.scheduleEditorValueParse.call(vm, 'first');
        jest.advanceTimersByTime(200);
        methods.scheduleEditorValueParse.call(vm, 'last');
        jest.advanceTimersByTime(799);
        expect(parseInlineMappingTokens).not.toHaveBeenCalled();

        jest.advanceTimersByTime(1);
        await flushPromises();

        expect(parseInlineMappingTokens).toHaveBeenCalledTimes(1);
        expect(parseInlineMappingTokens).toHaveBeenCalledWith('last', expect.any(Number));
    });

    it('inserts the picked candidate as a node, by name', () => {
        const vm = createVm('<p></p>');
        const run = jest.fn();
        const insertContent = jest.fn(() => ({ run }));
        const editor = { chain: () => ({ focus: () => ({ insertContent }) }) };

        methods.onOpenMappingModal.call(vm, editor);
        expect(vm.isMappingModalOpen).toBe(true);

        methods.onSelectMapping.call(vm, candidate('product.name'));

        expect(insertContent).toHaveBeenCalledWith({
            type: 'mappingToken',
            attrs: { path: 'product.name', scope: 'root' },
        });
        expect(run).toHaveBeenCalledTimes(1);
        expect(vm.isMappingModalOpen).toBe(false);
        expect(vm.activeEditor).toBeNull();
    });

    it('refuses to open the mapping modal while disabled', () => {
        const vm = createVm('<p></p>');
        vm.disabled = true;

        methods.onOpenMappingModal.call(vm, {
            chain: () => ({ focus: () => ({ insertContent: () => ({ run: () => {} }) }) }),
        });

        expect(vm.isMappingModalOpen).toBe(false);
    });

    it.each([
        { disabled: true, isEditorReady: true },
        { disabled: false, isEditorReady: false },
    ])('rejects edits and mapping insertion while disabled=$disabled and ready=$isEditorReady', (state) => {
        const vm = createVm('<p>Original text</p>');
        Object.assign(vm, state);
        const originalHtml = vm.editorHtml;
        const insertContent = jest.fn(() => ({ run: jest.fn() }));
        const editor = { chain: () => ({ focus: () => ({ insertContent }) }) };

        methods.onUpdateEditorHtml.call(vm, '<p>Stale update</p>');
        methods.onOpenMappingModal.call(vm, editor);
        expect(vm.isMappingModalOpen).toBe(false);
        vm.activeEditor = editor;
        methods.onSelectMapping.call(vm, candidate('product.name'));

        expect(vm.editorHtml).toBe(originalHtml);
        expect(vm.emitted).toEqual([]);
        expect(vm.isMappingModalOpen).toBe(false);
        expect(insertContent).not.toHaveBeenCalled();
    });

    it('knows the canonical texts of root candidates, item candidates and parsed tokens under their scope', () => {
        const vm = createVm('<p></p>', [candidate('category.name')]);
        vm.itemCandidates = [candidate('product.name')];
        vm.parsedTokens = [
            {
                path: 'product.productNumber',
                scope: 'item',
                match: '{{ map:item@product.productNumber }}',
                canonicalToken: '{{map:item@product.productNumber}}',
                offset: 0,
                insideMarkup: false,
                malformed: false,
            },
        ];

        expect(Object.fromEntries(computed.knownTokenTexts.call(vm) as Map<string, string>)).toEqual({
            'root:category.name': '{{map:category.name}}',
            'item:product.name': '{{map:item@product.name}}',
            'item:product.productNumber': '{{map:item@product.productNumber}}',
        });
    });

    it('leaves an item candidate without a canonical item token out of the known texts', () => {
        const vm = createVm('<p></p>', []);
        vm.itemCandidates = [{ ...candidate('product.name'), canonicalItemToken: null }];

        expect((computed.knownTokenTexts.call(vm) as Map<string, string>).size).toBe(0);
    });

    it('inserts a candidate picked from the current item group as an item node', () => {
        const vm = createVm('<p></p>');
        const insertContent = jest.fn(() => ({ run: jest.fn() }));

        methods.onOpenMappingModal.call(vm, { chain: () => ({ focus: () => ({ insertContent }) }) });
        methods.onSelectMapping.call(vm, candidate('product.name'), 'item');

        expect(insertContent).toHaveBeenCalledWith({
            type: 'mappingToken',
            attrs: { path: 'product.name', scope: 'item' },
        });
    });
});
