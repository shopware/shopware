import type { ContentLayoutWriteRow } from 'src/core/service/api/content-system-layout-write.api.service';
import Entity from 'src/core/data/entity.data';
import { createContentLayoutRepository } from '../../../util/content-layout-repository.util';
import { computed, createEditor, methods } from './fixtures';

const { cloneDeep } = Shopware.Utils.object;

describe('a save that conflicts with a write made elsewhere', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    const conflict = () =>
        Object.assign(new Error('Conflict'), {
            response: {
                status: 409,
                data: {
                    errors: [
                        {
                            code: 'CONTENT_SYSTEM__LAYOUT_VERSION_CONFLICT',
                            detail: 'Content layout "layout-1" was modified concurrently.',
                        },
                    ],
                },
            },
        });

    function createConflictingEditor() {
        const editor = createEditor([{ id: 'text', component: 'Sw:Content:Text', properties: { text: 'Saved' } }]);
        const repository = Shopware.Service('repositoryFactory').create('content_layout');
        const write = jest
            .fn<Promise<Record<string, string>>, [ContentLayoutWriteRow[]]>()
            .mockRejectedValueOnce(conflict());
        const service = {
            write,
            liveRevisionIds: jest.fn((ids: string[]) =>
                Promise.resolve(Object.fromEntries(ids.map((id) => [id, 'revision-elsewhere']))),
            ),
        };
        const current = new Entity(editor.layout.id, 'content_layout', {
            ...cloneDeep(editor.layout),
            layout: [{ id: 'text', component: 'Sw:Content:Text', properties: { text: 'Changed elsewhere' } }],
        });
        jest.spyOn(repository, 'get').mockResolvedValue(current);
        editor.layout.liveRevisionId = 'revision-opened';
        Object.assign(editor.openLayouts[0], { isNew: false, savedState: methods.serializeLayoutState(editor.layout) });
        editor.layout.layout[0].properties = { text: 'Edited here' };
        Object.assign(editor, {
            layoutRepository: createContentLayoutRepository(repository, service as never),
            isLoading: false,
            isSavingAll: false,
            isWorkspaceTransitioning: false,
            pendingMutationCount: 0,
            isLayoutDirty: methods.isLayoutDirty,
            isLayoutDiscardable: methods.isLayoutDiscardable,
            $refs: {},
            editorStore: { removeLayout: jest.fn(), initialize: jest.fn() },
        });

        return { editor, write };
    }

    it('asks to discard the changes instead of showing the API detail, and keeps the edits', async () => {
        const { editor } = createConflictingEditor();

        expect(await methods.saveOpenLayout.call(editor, editor.layout.id)).toBe(false);

        expect(editor.openLayouts[0]).toMatchObject({
            hasConflict: true,
            saveError: 'sw-experience-studio.detail.messageSaveConflict',
        });
        expect(editor.layout.layout[0].properties).toEqual({ text: 'Edited here' });
        expect(editor.diagnoseLayout).not.toHaveBeenCalled();
    });

    it('loads the current version on discard, so the next save names the live revision written elsewhere', async () => {
        const { editor, write } = createConflictingEditor();
        await methods.saveOpenLayout.call(editor, editor.layout.id);
        write.mockResolvedValue({ [editor.layout.id]: 'revision-saved' });

        await methods.onDiscardLayout.call(editor, editor.layout.id);

        const openLayout = editor.openLayouts[0];
        expect(openLayout.hasConflict).toBe(false);
        expect(openLayout.saveError).toBeNull();
        expect(editor.layout).toBe(openLayout.layout);
        expect(editor.layout.layout[0].properties).toEqual({ text: 'Changed elsewhere' });
        expect(methods.isLayoutDirty.call(editor, openLayout)).toBe(false);

        editor.layout.layout[0].properties = { text: 'Edited again' };
        expect(await methods.saveOpenLayout.call(editor, editor.layout.id)).toBe(true);
        expect(write.mock.calls.map(([[row]]) => row.expectedHeadRevisionId)).toEqual([
            'revision-opened',
            'revision-elsewhere',
        ]);
    });

    it('lists and discards a conflicted layout whose edits were undone, loading the current version', async () => {
        const { editor } = createConflictingEditor();
        await methods.saveOpenLayout.call(editor, editor.layout.id);
        editor.layout.layout[0].properties = { text: 'Saved' };
        expect(methods.isLayoutDirty.call(editor, editor.openLayouts[0])).toBe(false);

        expect(computed.changedLayouts.call(editor)).toEqual([{ id: editor.layout.id, name: editor.layout.name }]);

        await methods.onDiscardLayout.call(editor, editor.layout.id);

        expect(editor.openLayouts[0].hasConflict).toBe(false);
        expect(editor.layout.layout[0].properties).toEqual({ text: 'Changed elsewhere' });
    });

    it('keeps the conflict when the current version cannot be loaded', async () => {
        const { editor } = createConflictingEditor();
        await methods.saveOpenLayout.call(editor, editor.layout.id);
        jest.spyOn(editor.layoutRepository, 'get').mockRejectedValue(new Error('Network down'));

        await methods.onDiscardLayout.call(editor, editor.layout.id);

        expect(editor.openLayouts[0]).toMatchObject({ hasConflict: true, isSaving: false });
        expect(editor.layout.layout[0].properties).toEqual({ text: 'Edited here' });
        expect(editor.createNotificationError).toHaveBeenCalledWith({
            message: 'sw-experience-studio.detail.messageLoadCurrentError',
        });
    });
});
