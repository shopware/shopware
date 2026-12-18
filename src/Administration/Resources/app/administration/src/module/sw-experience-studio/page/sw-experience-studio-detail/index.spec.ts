import type { ContentElementNode } from 'src/core/service/content-element.types';
import type { ContentLayoutDraftMutationResponse } from 'src/core/service/api/content-system-layout-draft-mutation.api.service';
import detailComponent from './index';

describe('module/sw-experience-studio/page/sw-experience-studio-detail', () => {
    const methods = (detailComponent as unknown as { methods: Record<string, (...args: unknown[]) => unknown> }).methods;

    const mutationResponse = (
        layout: ContentElementNode[],
        affectedElementIds: string[] = [],
    ): ContentLayoutDraftMutationResponse => ({
        layout,
        resolutions: {},
        diagnostics: {
            wellFormed: true,
            resolvable: true,
            violations: [],
        },
        affectedElementIds,
        orphaned: [],
        droppedWiring: [],
        droppedProperties: {},
    });

    it('uses layout rootSource for draft mutation payloads', () => {
        const vm = {
            layout: {
                rootSource: 'product',
            },
            getLayoutRootSource: methods.getLayoutRootSource,
        };

        expect(methods.resolveMutationRootSource.call(vm)).toBe('product');
    });

    it('returns null rootSource when no rootSource is set', () => {
        const vm = {
            layout: {
                rootSource: null,
            },
            getLayoutRootSource: methods.getLayoutRootSource,
        };

        expect(methods.resolveMutationRootSource.call(vm)).toBeNull();
    });

    it('stores violations returned by draft diagnosis', async () => {
        const violation = {
            code: 'invalid_mapping',
            scope: 'binding',
            severity: 'error',
            elementId: 'element-1',
            key: 'text',
            message: 'Invalid mapping',
            candidates: [],
        };
        const diagnose = jest.fn().mockResolvedValue({
            resolutions: {},
            diagnostics: {
                wellFormed: true,
                resolvable: false,
                violations: [violation],
            },
        });
        const vm = {
            layout: {
                layout: [{ id: 'element-1', component: 'Sw:Content:Text' }],
            },
            diagnostics: [],
            diagnoseRequestSequence: 0,
            latestDiagnoseRequestId: 0,
            draftMutationService: () => ({ diagnose }),
            getLayoutRootSource: () => 'category',
        };

        await methods.diagnoseLayout.call(vm);

        expect(diagnose).toHaveBeenCalledWith({
            layout: [{ id: 'element-1', component: 'Sw:Content:Text' }],
            rootSource: 'category',
        });
        expect(vm.diagnostics).toEqual([violation]);
    });

    it('debounces diagnoses while the layout is changing', async () => {
        jest.useFakeTimers();
        const diagnose = jest.fn().mockResolvedValue({ diagnostics: { violations: [] } });
        const vm = {
            layout: { layout: [] },
            diagnostics: [],
            diagnoseRequestSequence: 0,
            latestDiagnoseRequestId: 0,
            diagnoseTimeoutId: null as number | null,
            draftMutationService: () => ({ diagnose }),
            getLayoutRootSource: () => 'category',
            diagnoseLayout() {
                return methods.diagnoseLayout.call(this);
            },
        };

        methods.scheduleDiagnoseLayout.call(vm);
        jest.advanceTimersByTime(200);
        methods.scheduleDiagnoseLayout.call(vm);
        jest.advanceTimersByTime(799);
        expect(diagnose).not.toHaveBeenCalled();

        jest.advanceTimersByTime(1);
        await flushPromises();

        expect(diagnose).toHaveBeenCalledTimes(1);
        jest.useRealTimers();
    });

    it('creates draft mutation payload from typed layout elements and rootSource', () => {
        const element: ContentElementNode = {
            id: 'element-1',
            component: 'Sw:Content:Text',
            properties: {
                text: 'Hello',
            },
        };
        const vm = {
            resolveMutationRootSource: () => null,
        };

        const payload = methods.createDraftMutationPayload.call(vm, [element], {
            type: 'Sw:Content:Text',
        });

        expect(payload).toEqual({
            layout: [element],
            rootSource: null,
            type: 'Sw:Content:Text',
        });
    });

    it('carries attributed specification values into the draft mutation request body', () => {
        const element: ContentElementNode = {
            id: 'element-1',
            component: 'Sw:Content:Text',
            attributedSpecifications: {
                'Sw:Content:Text': 'SwagBlog',
                headline: 'SwagPromotion',
            },
        };
        const vm = {
            resolveMutationRootSource: () => null,
        };

        const payload = methods.createDraftMutationPayload.call(vm, [element], {}) as { layout: ContentElementNode[] };

        expect(payload.layout[0].attributedSpecifications).toEqual({
            'Sw:Content:Text': 'SwagBlog',
            headline: 'SwagPromotion',
        });
    });

    it.each([
        ['product', { entityType: 'product', entityId: null, salesChannelId: null }],
        ['swag-sidebar', null],
    ])('resolves the preview context of a layout rooted on %s', (rootSource, expected) => {
        const vm = {
            availableLayoutTypes: ['product'],
            getLayoutRootSource: methods.getLayoutRootSource,
            resolveAssignedPreviewContext: jest.fn().mockReturnValue(null),
        };

        expect(methods.resolvePreviewContext.call(vm, { rootSource })).toEqual(expected);
    });

    it('does not load a default preview entity without a preview entity type', async () => {
        const repositoryFactory = { create: jest.fn() };
        const vm = {
            previewEntityId: null,
            previewEntityType: null,
            frames: [{ id: 'frame-header', layoutId: 'layout-header', previewEntityId: null }],
            activeFrameId: 'frame-header',
            workspaceStore: { activeWorkspace: { id: 'workspace' } },
            repositoryFactory,
            defaultPreviewEntityCriteria: {},
        };

        await methods.loadDefaultPreviewEntity.call(vm);

        expect(repositoryFactory.create).not.toHaveBeenCalled();
    });

    it('loads first preview entity when assignment does not provide one', async () => {
        const vm = {
            activeFrameId: 'frame',
            frames: [{ id: 'frame', previewEntityId: null }],
            previewEntityId: null,
            previewEntityType: 'category',
            workspaceStore: { activeWorkspace: { id: 'workspace' } },
            repositoryFactory: {
                create: jest.fn().mockReturnValue({
                    search: jest.fn().mockResolvedValue({
                        first: () => ({ id: 'entity-1' }),
                    }),
                }),
            },
            defaultPreviewEntityCriteria: {},
        };

        await methods.loadDefaultPreviewEntity.call(vm);

        expect(vm.previewEntityId).toBe('entity-1');
    });

    it('moves element via structural draft mutation', async () => {
        const executeStructuralDraftMutation = jest.fn().mockResolvedValue(undefined);
        const normalizeMoveIndex = jest.fn().mockReturnValue(1);
        const vm = {
            layout: {
                layout: [
                    {
                        id: 'element-1',
                        component: 'Sw:Content:Text',
                    },
                ],
            },
            allowSave: true,
            executeStructuralDraftMutation,
            normalizeMoveIndex,
            pendingElementOperations: [],
            whileElementOperationPending: methods.whileElementOperationPending,
        };

        await methods.onMoveElement.call(vm, {
            elementId: 'element-1',
            newParentElementId: 'parent-1',
            newSlotName: 'main',
            newIndex: 2,
        });

        expect(executeStructuralDraftMutation).toHaveBeenCalledWith(
            'move',
            {
                elementId: 'element-1',
                newParentId: 'parent-1',
                newSlot: 'main',
                index: 1,
            },
            expect.any(Function),
        );
    });

    /**
     * The tree places the pending row where it was dropped, before the moved element leaves the list.
     * @behavior
     * @see https://github.com/shopware/shopware/pull/23932#discussion_r4967419658
     */
    it('keeps the drop index as the target of a pending move', async () => {
        const vm = {
            layout: { layout: [{ id: 'element-1', component: 'Sw:Content:Text' }] },
            allowSave: true,
            normalizeMoveIndex: jest.fn().mockReturnValue(1),
            pendingElementOperations: [] as unknown[],
            whileElementOperationPending: methods.whileElementOperationPending,
            executeStructuralDraftMutation: jest.fn(),
        };
        let pendingTargetIndex: unknown;
        vm.executeStructuralDraftMutation.mockImplementation(() => {
            pendingTargetIndex = (vm.pendingElementOperations[0] as { target: { index: number } }).target.index;

            return Promise.resolve();
        });

        await methods.onMoveElement.call(vm, {
            elementId: 'element-1',
            newParentElementId: 'parent-1',
            newSlotName: 'main',
            newIndex: 2,
        });

        expect(pendingTargetIndex).toBe(2);
    });

    it.each([
        [
            'map-property',
            { type: 'root', id: 'category', path: 'name' },
        ],
        [
            'unmap-property',
            null,
        ],
    ] as const)('changes an element mapping via the %s draft mutation', async (operation, source) => {
        const executeStructuralDraftMutation = jest.fn().mockResolvedValue(undefined);
        const layout = [{ id: 'element-1', component: 'Sw:Content:Text' }];
        const vm = {
            layout: { layout },
            executeStructuralDraftMutation,
            resolveMutationRootSource: jest.fn().mockReturnValue('category'),
            notifyMutationError: jest.fn(),
        };

        await methods.onElementMappingChange.call(vm, {
            elementId: 'element-1',
            propertyKey: 'text',
            source,
            contextType: 'single',
        });

        expect(executeStructuralDraftMutation).toHaveBeenCalledWith(
            operation,
            {
                elementId: 'element-1',
                propertyKey: 'text',
                ...(source === null ? {} : { source, scope: 'root' }),
            },
            expect.any(Function),
        );
    });

    it('sends the item scope a mapping was chosen with', async () => {
        const executeStructuralDraftMutation = jest.fn().mockResolvedValue(undefined);
        const source = { type: 'root', id: 'product', path: 'cover' };

        await methods.onElementMappingChange.call(
            {
                layout: { layout: [] },
                executeStructuralDraftMutation,
                resolveMutationRootSource: jest.fn().mockReturnValue('category'),
            },
            { elementId: 'card-image', propertyKey: 'media', source, contextType: 'single', scope: 'item' },
        );

        expect(executeStructuralDraftMutation).toHaveBeenCalledWith(
            'map-property',
            { elementId: 'card-image', propertyKey: 'media', source, scope: 'item' },
            expect.any(Function),
        );
    });

    it('offers the catalogue of the item source enclosing the selected element', () => {
        const coverCandidate = { path: 'product.cover' };
        const getBySource = jest.fn((source: string | null) => (source === 'product' ? [coverCandidate] : []));
        const computedProperties = (
            detailComponent as unknown as { computed: Record<string, (...args: unknown[]) => unknown> }
        ).computed;
        const context = {
            layout: {
                layout: [
                    {
                        id: 'listing',
                        component: 'Sw:Product:Listing',
                        slots: { 'product-card': [{ id: 'card-image', component: 'Sw:Media:Image' }] },
                    },
                    { id: 'page-image', component: 'Sw:Media:Image' },
                ],
            },
            selectedElementId: 'card-image',
            elementTypeStore: {
                getByName: (component: string) =>
                    component === 'Sw:Product:Listing'
                        ? { slots: [{ name: 'product-card', repeat: { over: 'listing', as: 'product' } }] }
                        : null,
            },
            mappingCandidateStore: { getBySource },
        };

        expect(computedProperties.selectedElementItemMappingCandidates.call(context)).toEqual([coverCandidate]);
        expect(
            computedProperties.mappingCandidates.call({
                ...context,
                getLayoutRootSource: () => 'product',
            }),
        ).toEqual([coverCandidate]);
        expect(
            computedProperties.selectedElementItemMappingCandidates.call({ ...context, selectedElementId: 'page-image' }),
        ).toEqual([]);
        expect(getBySource).toHaveBeenLastCalledWith(null);
        expect(
            computedProperties.selectedElementItemMappingCandidates.call({ ...context, selectedElementId: null }),
        ).toEqual([]);
    });

    it('offers each translated element the catalogue of the item source enclosing it, once per element', () => {
        const coverCandidate = { path: 'product.cover' };
        const getBySource = jest.fn((source: string | null) => (source === 'product' ? [coverCandidate] : []));
        const computedProperties = (
            detailComponent as unknown as { computed: Record<string, (...args: unknown[]) => unknown> }
        ).computed;
        const cardText = { id: 'card-text', component: 'Sw:Content:Text' };
        const pageText = { id: 'page-text', component: 'Sw:Content:Text' };
        const context = {
            layout: {
                layout: [
                    { id: 'listing', component: 'Sw:Product:Listing', slots: { 'product-card': [cardText] } },
                    pageText,
                ],
            },
            translationFields: [
                { element: cardText },
                { element: cardText },
                { element: pageText },
            ],
            elementTypeStore: {
                getByName: (component: string) =>
                    component === 'Sw:Product:Listing'
                        ? { slots: [{ name: 'product-card', repeat: { over: 'listing', as: 'product' } }] }
                        : null,
            },
            mappingCandidateStore: { getBySource },
        };

        expect(computedProperties.translationItemMappingCandidates.call(context)).toEqual({
            'card-text': [coverCandidate],
            'page-text': [],
        });
        expect(getBySource.mock.calls).toEqual([['product'], [null]]);
        expect(computedProperties.translationItemMappingCandidates.call({ ...context, layout: null })).toEqual({
            'card-text': [],
            'page-text': [],
        });
    });

    it('calls move mutation endpoint for move operations', async () => {
        const moveElement = jest.fn().mockResolvedValue(mutationResponse([]));
        const vm = {
            draftMutationService: () => ({
                moveElement,
            }),
            resolveMutationRootSource: () => null,
            createDraftMutationPayload: jest.fn().mockReturnValue({
                layout: [],
                rootSource: 'category',
                elementId: 'element-1',
                newParentId: null,
                newSlot: null,
            }),
        };

        await methods.requestDraftMutation.call(vm, 'move', [], {
            elementId: 'element-1',
            newParentId: null,
            newSlot: null,
        });

        expect(moveElement).toHaveBeenCalledWith({
            layout: [],
            rootSource: 'category',
            elementId: 'element-1',
            newParentId: null,
            newSlot: null,
        });
    });

    it.each(['parent', 'child', 'grandchild'])('rejects moving a subtree into its own %s element', (targetId) => {
        const vm = {
            layout: {
                layout: [
                    {
                        id: 'parent',
                        component: 'Sw:Layout:Container',
                        slots: {
                            main: [
                                {
                                    id: 'child',
                                    component: 'Sw:Content:Text',
                                    slots: {
                                        main: [{ id: 'grandchild', component: 'Sw:Content:Text' }],
                                    },
                                },
                            ],
                        },
                    },
                ],
            },
        };

        expect(
            methods.validateMoveTarget.call(vm, {
                elementId: 'parent',
                newParentElementId: targetId,
                newSlotName: 'main',
                newIndex: 0,
            }),
        ).toBe(false);
    });

    it('allows moving an element into a separate subtree', () => {
        const vm = {
            layout: {
                layout: [
                    { id: 'source', component: 'Sw:Content:Text' },
                    { id: 'target', component: 'Sw:Layout:Container', slots: { main: [] } },
                ],
            },
            canInsertIntoSlot: () => true,
            moveDetachesItemBindings: () => false,
        };

        expect(
            methods.validateMoveTarget.call(vm, {
                elementId: 'source',
                newParentElementId: 'target',
                newSlotName: 'main',
                newIndex: 0,
            }),
        ).toBe(true);
    });

    it('adjusts move index when reordering in same slot', () => {
        const layout = [
            {
                id: 'parent',
                component: 'Sw:Layout:Container',
                slots: {
                    main: [
                        { id: 'a', component: 'Sw:Content:Text' },
                        { id: 'b', component: 'Sw:Content:Text' },
                        { id: 'c', component: 'Sw:Content:Text' },
                    ],
                },
            },
        ];
        const vm = {
            resolveMoveTargetElements: methods.resolveMoveTargetElements,
        };

        const normalizedIndex = methods.normalizeMoveIndex.call(vm, layout, {
            elementId: 'a',
            newParentElementId: 'parent',
            newSlotName: 'main',
            newIndex: 2,
        });

        expect(normalizedIndex).toBe(1);
    });
});
