import detailComponent from '../index';

const { methods, computed } = detailComponent as unknown as {
    methods: Record<string, (...args: unknown[]) => unknown>;
    computed: Record<string, (...args: unknown[]) => unknown>;
};

describe('module/sw-experience-studio/page/sw-experience-studio-detail opening a stored layout', () => {
    const layout = {
        id: 'layout-product',
        rootSource: 'product',
        productContentLayouts: [{ productId: 'product-id', salesChannelId: 'sales-channel-id' }],
    };

    function createLayoutOpener(getEntityTypes: jest.Mock) {
        const vm = {
            availableLayoutTypes: [] as string[],
            layoutTypesRequest: null as Promise<void> | null,
            layoutTypeLoadError: null as string | null,
            isLoadingLayoutTypes: false,
            ensureLayoutTypesLoaded: methods.ensureLayoutTypesLoaded,
            loadLayoutTypes: methods.loadLayoutTypes,
            entityTypeService: () => ({ getEntityTypes }),
            openLayouts: [] as unknown[],
            frames: [] as unknown[],
            layout: null as typeof layout | null,
            isLoading: false,
            isLayoutPickerOpen: true,
            layoutRepository: { get: jest.fn().mockResolvedValue(layout) },
            layoutLoadCriteria: {},
            createOpenLayoutState: jest.fn().mockReturnValue({ id: layout.id, layout }),
            createPreviewFrame: methods.createPreviewFrame,
            previewLanguageContext: null,
            activateLayout: jest.fn(),
            applyPreviewContextDefaults: methods.applyPreviewContextDefaults,
            loadDefaultPreviewEntity: jest.fn().mockResolvedValue(undefined),
            syncActiveLayoutState: jest.fn(),
            diagnoseLayout: jest.fn(),
            $nextTick: jest.fn().mockResolvedValue(undefined),
            $refs: { experienceStudioCanvas: { fitCanvasToFrame: jest.fn(), fitCanvasToFrames: jest.fn() } },
            createNotificationError: jest.fn(),
            $t: (key: string) => key,
            previewEntityId: null as string | null,
            previewSalesChannelId: null as string | null,
            getLayoutRootSource: methods.getLayoutRootSource,
            getFirstAssociationEntry: methods.getFirstAssociationEntry,
            resolvePreviewContext: methods.resolvePreviewContext,
        };
        vm.activateLayout.mockImplementation(() => {
            vm.layout = layout;
        });
        Object.defineProperties(vm, {
            resolvedPreviewContext: {
                get: () => methods.resolvePreviewContext.call(vm, vm.layout),
            },
        });
        // The page starts the entity type request when it is created.
        void methods.ensureLayoutTypesLoaded.call(vm);

        return vm;
    }

    function pendingEntityTypes() {
        let resolveEntityTypes: (types: string[]) => void = () => undefined;
        const getEntityTypes = jest.fn().mockReturnValue(
            new Promise<string[]>((resolve) => {
                resolveEntityTypes = resolve;
            }),
        );

        return { getEntityTypes, resolveEntityTypes: (types: string[]) => resolveEntityTypes(types) };
    }

    /**
     * A template can be assigned to thousands of products, and a frame starts with one of them.
     * @characterization
     */
    it('reads only one assignment of each kind with a stored layout', () => {
        const criteria = computed.layoutLoadCriteria.call({}) as InstanceType<typeof Shopware.Data.Criteria>;
        const { associations = {} } = criteria.parse();

        expect(Object.entries(associations).map(([name, association]) => [name, association.limit])).toEqual([
            ['productContentLayouts', 1],
            ['categoryContentLayouts', 1],
            ['landingPageContentLayouts', 1],
        ]);
    });

    it('fetches the layout while the entity type request is pending', async () => {
        const { getEntityTypes, resolveEntityTypes } = pendingEntityTypes();
        const vm = createLayoutOpener(getEntityTypes);

        const open = methods.openLayoutById.call(vm, layout.id);
        await flushPromises();
        expect(vm.layoutRepository.get).toHaveBeenCalledWith(layout.id, Shopware.Context.api, vm.layoutLoadCriteria);

        resolveEntityTypes(['product']);
        await open;
    });

    it('creates no frame before the entity type request settles', async () => {
        const { getEntityTypes, resolveEntityTypes } = pendingEntityTypes();
        const vm = createLayoutOpener(getEntityTypes);

        const open = methods.openLayoutById.call(vm, layout.id);
        await flushPromises();
        expect(vm.frames).toEqual([]);

        resolveEntityTypes(['product']);
        await open;

        expect(vm.frames).toHaveLength(1);
    });

    it('applies the preview context with entity types loaded while the layout was opening', async () => {
        const { getEntityTypes, resolveEntityTypes } = pendingEntityTypes();
        const vm = createLayoutOpener(getEntityTypes);

        const open = methods.openLayoutById.call(vm, layout.id);
        await flushPromises();
        resolveEntityTypes(['product']);
        await open;

        expect(vm.previewEntityId).toBe('product-id');
        expect(vm.previewSalesChannelId).toBe('sales-channel-id');
    });

    async function openLayoutAfterFailedEntityTypeRequest() {
        const getEntityTypes = jest
            .fn()
            .mockRejectedValueOnce(new Error('Entity types unavailable'))
            .mockResolvedValueOnce(['product']);
        const vm = createLayoutOpener(getEntityTypes);
        await vm.layoutTypesRequest;

        await methods.openLayoutById.call(vm, layout.id);

        return { getEntityTypes, vm };
    }

    it('does not request the entity types again when a layout opens after a failed request', async () => {
        const { getEntityTypes } = await openLayoutAfterFailedEntityTypeRequest();

        expect(getEntityTypes).toHaveBeenCalledTimes(1);
    });

    it('opens the layout without a preview context after a failed entity type request', async () => {
        const { vm } = await openLayoutAfterFailedEntityTypeRequest();

        expect(vm.frames).toHaveLength(1);
        expect(vm.previewEntityId).toBeNull();
    });
});
