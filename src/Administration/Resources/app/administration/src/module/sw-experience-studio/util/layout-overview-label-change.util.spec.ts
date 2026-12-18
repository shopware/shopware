/**
 * @sw-package discovery
 */
import { changeLayoutLabel } from './layout-overview-label-change.util';

function mockLabelService() {
    const labelService = {
        assign: jest.fn((payload: { layoutIds: string[]; labelId?: string; label?: { name: string } }) =>
            Promise.resolve({
                label: { id: payload.labelId ?? 'new-label', name: payload.label?.name ?? 'Legal', color: 'grey' },
                assigned: payload.layoutIds.length - 1,
                notAssigned: 1,
                notAssignedLayoutIds: ['gone'],
            }),
        ),
        unassign: jest.fn((_labelId: string, layoutIds: string[]) =>
            Promise.resolve({ unassigned: layoutIds.length, notUnassigned: 0, notUnassignedLayoutIds: [] }),
        ),
    };

    jest.spyOn(Shopware, 'Service').mockImplementation(((name: string) => {
        return { contentSystemLayoutLabelService: labelService }[name];
    }) as never);

    return labelService;
}

describe('module/sw-experience-studio/util/layout-overview-label-change.util', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    /**
     * An item that a different user deleted meanwhile is not part of the change.
     * @characterization
     */
    it('adds a label to the items that still exist and names the missing ones', async () => {
        const labelService = mockLabelService();

        const result = await changeLayoutLabel({ action: 'assign', labelId: 'legal' }, [
            'hero',
            'gone',
        ]);

        expect(labelService.assign).toHaveBeenCalledWith({ layoutIds: ['hero', 'gone'], labelId: 'legal' });
        expect(result).toEqual({
            change: { labelId: 'legal', hasLabel: true, layoutIds: ['hero'] },
            label: { id: 'legal', name: 'Legal' },
            changedCount: 1,
            missingIds: ['gone'],
            missingCount: 1,
        });
    });

    /** @characterization */
    it('creates a label and adds the label the server answers', async () => {
        const labelService = mockLabelService();

        const result = await changeLayoutLabel({ action: 'create', label: { name: 'Autumn 2026', color: 'orange' } }, [
            'hero',
            'gone',
        ]);

        expect(labelService.assign).toHaveBeenCalledWith({
            layoutIds: ['hero', 'gone'],
            label: { name: 'Autumn 2026', color: 'orange' },
        });
        expect(result.change).toEqual({ labelId: 'new-label', hasLabel: true, layoutIds: ['hero'] });
        expect(result.label).toEqual({ id: 'new-label', name: 'Autumn 2026' });
    });

    /** @characterization */
    it('removes a label from the items', async () => {
        const labelService = mockLabelService();

        const result = await changeLayoutLabel({ action: 'unassign', labelId: 'legal' }, [
            'hero',
            'spring',
        ]);

        expect(labelService.unassign).toHaveBeenCalledWith('legal', ['hero', 'spring']);
        expect(result).toEqual({
            change: { labelId: 'legal', hasLabel: false, layoutIds: ['hero', 'spring'] },
            label: null,
            changedCount: 2,
            missingIds: [],
            missingCount: 0,
        });
    });
});
