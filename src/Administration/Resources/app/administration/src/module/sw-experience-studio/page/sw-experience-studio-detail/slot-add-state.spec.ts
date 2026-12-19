import detailComponent from './index';

describe('module/sw-experience-studio/page/sw-experience-studio-detail slot add state', () => {
    const methods = (detailComponent as unknown as { methods: Record<string, (...args: unknown[]) => unknown> }).methods;

    const textType = { name: 'Sw:Content:Text', slots: [] };
    const container = {
        name: 'Sw:Grid:Container',
        slots: [
            { name: 'single', maxElements: 1, allowList: [] },
            { name: 'open', maxElements: null, allowList: [] },
            { name: 'text-only', maxElements: 2, allowList: ['Sw:Content:Text'] },
            { name: 'unregistered-only', maxElements: null, allowList: ['Plugin:Removed'] },
        ],
    };
    const allTypes = [
        textType,
        container,
    ];

    function createVm() {
        return {
            elementTypeStore: {
                allTypes,
                getByName: (name: string) => allTypes.find((type) => type.name === name) ?? null,
            },
            getStructurallyAvailableTypesForSlot: methods.getStructurallyAvailableTypesForSlot,
        };
    }

    function parentWith(slots: Record<string, Array<{ id: string; component: string }>>) {
        return { id: 'parent', component: 'Sw:Grid:Container', slots };
    }

    /** @characterization */
    it('reports a slot that reached its element limit', () => {
        const parent = parentWith({ single: [{ id: 'a', component: 'Sw:Content:Text' }] });

        expect(methods.getSlotAddBlocker.call(createVm(), parent, 'single')).toEqual({
            reason: 'slot-full',
            maxElements: 1,
        });
    });

    /** @characterization */
    it('reports a slot whose allow list names no registered type', () => {
        expect(methods.getSlotAddBlocker.call(createVm(), parentWith({}), 'unregistered-only')).toEqual({
            reason: 'no-type-available',
        });
    });

    /** @characterization */
    it.each([
        ['a slot below its limit', 'single', {}],
        ['a slot without limit', 'open', { open: [{ id: 'a', component: 'Sw:Content:Text' }] }],
        ['a slot with a registered allowed type', 'text-only', { 'text-only': [{ id: 'a', component: 'Sw:Content:Text' }] }],
        ['a stored slot the type does not define', 'legacy', {}],
    ])('allows adding to %s', (_label, slotName, slots) => {
        expect(methods.getSlotAddBlocker.call(createVm(), parentWith(slots), slotName)).toBeNull();
    });

    /** @characterization */
    it('reports no blocker while no element types are known', () => {
        const vm = {
            elementTypeStore: { allTypes: [], getByName: () => null },
            getStructurallyAvailableTypesForSlot: methods.getStructurallyAvailableTypesForSlot,
        };

        expect(methods.getSlotAddBlocker.call(vm, parentWith({}), 'single')).toBeNull();
    });

    /** @characterization */
    it('offers the registered types of the allow list', () => {
        const types = methods.getStructurallyAvailableTypesForSlot.call(createVm(), parentWith({}), 'text-only');

        expect(types).toEqual([textType]);
    });

    /** @characterization */
    it('offers no type for a slot that reached its element limit', () => {
        const parent = parentWith({ single: [{ id: 'a', component: 'Sw:Content:Text' }] });

        expect(methods.getStructurallyAvailableTypesForSlot.call(createVm(), parent, 'single')).toEqual([]);
    });

    /** @characterization */
    it('rejects inserting into a full slot unless the element moves within it', () => {
        const vm = createVm();
        const parent = parentWith({ single: [{ id: 'a', component: 'Sw:Content:Text' }] });

        expect(methods.canInsertIntoSlot.call(vm, 'Sw:Grid:Container', 'single', 'Sw:Content:Text', parent)).toBe(false);
        expect(methods.canInsertIntoSlot.call(vm, 'Sw:Grid:Container', 'single', 'Sw:Content:Text', parent, 'a')).toBe(true);
    });
});
