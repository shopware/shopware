import type { ContentLayoutWriteRow } from 'src/core/service/api/content-system-layout-write.api.service';
import Entity from 'src/core/data/entity.data';
import { createContentLayoutRepository } from '../../../util/content-layout-repository.util';
import { createEditor, methods } from './fixtures';

const { cloneDeep } = Shopware.Utils.object;

describe('saving a layout through the layout write route', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    function createWriteService() {
        const finishes: Array<() => void> = [];
        const write = jest.fn(
            (rows: ContentLayoutWriteRow[]) =>
                new Promise<Record<string, string>>((resolve) => {
                    finishes.push(() => resolve({ [rows[0].id]: `written-${write.mock.calls.length}` }));
                }),
        );

        return {
            service: {
                write,
                liveRevisionIds: jest.fn((ids: string[]) =>
                    Promise.resolve(Object.fromEntries(ids.map((id) => [id, 'live-after-reload']))),
                ),
            },
            finishWrite: () => finishes.shift()?.(),
        };
    }

    it.each(['write', 'reload'])(
        'keeps edits made during the first %s and names the revision it wrote on the next save',
        async (phase) => {
            const editor = createEditor([{ id: 'text', component: 'Sw:Content:Text', properties: { text: 'Original' } }]);
            const original = editor.layout;
            const repository = Shopware.Service('repositoryFactory').create('content_layout');
            const { service, finishWrite } = createWriteService();
            const submitted = {
                ...original.getOrigin(),
                id: original.id,
                name: original.name,
                rootSource: original.rootSource,
                layout: cloneDeep(original.layout),
            };
            let finishReload!: () => void;
            const get = jest.spyOn(repository, 'get').mockImplementation(
                () =>
                    new Promise((resolve) => {
                        finishReload = () => resolve(new Entity(original.id, 'content_layout', cloneDeep(submitted)));
                    }),
            );
            Object.assign(editor, {
                layoutRepository: createContentLayoutRepository(repository, service as never),
            });

            const saving = methods.saveOpenLayout.call(editor, original.id);
            await flushPromises();
            if (phase === 'reload') {
                finishWrite();
                await flushPromises();
            }
            editor.layout.name = 'Edited name';
            editor.layout.layout[0].properties = { text: 'Edited while saving' };
            if (phase === 'write') {
                finishWrite();
                await flushPromises();
            }
            finishReload();

            expect(await saving).toBe(true);
            expect(editor.layout.name).toBe('Edited name');
            expect(editor.layout.layout[0].properties).toEqual({ text: 'Edited while saving' });
            expect(methods.isLayoutDirty.call(editor, editor.openLayouts[0])).toBe(true);
            expect(JSON.parse(editor.openLayouts[0].savedState)).toMatchObject({ name: 'Layout' });

            get.mockResolvedValueOnce(null);
            const second = methods.saveOpenLayout.call(editor, original.id);
            await flushPromises();
            finishWrite();
            expect(await second).toBe(true);

            expect(service.write).toHaveBeenCalledTimes(2);
            expect(service.write.mock.calls[0][0]).toEqual([
                expect.objectContaining({
                    expectedHeadRevisionId: null,
                    fields: { name: 'Layout', rootSource: 'category' },
                }),
            ]);
            expect(service.write.mock.calls[1][0]).toEqual([
                expect.objectContaining({
                    expectedHeadRevisionId: 'written-1',
                    layout: editor.layout.layout,
                    fields: { name: 'Edited name' },
                }),
            ]);
        },
    );

    it.each(['failed', 'missing'])('names the written revision after a %s reload', async (reload) => {
        const editor = createEditor();
        const repository = Shopware.Service('repositoryFactory').create('content_layout');
        const { service, finishWrite } = createWriteService();
        const get = jest.spyOn(repository, 'get');
        if (reload === 'failed') {
            get.mockRejectedValue(new Error('Network down'));
        } else {
            get.mockResolvedValue(null);
        }
        Object.assign(editor, { layoutRepository: createContentLayoutRepository(repository, service as never) });

        const saving = methods.saveOpenLayout.call(editor, editor.layout.id);
        await flushPromises();
        finishWrite();
        expect(await saving).toBe(true);
        expect(editor.openLayouts[0].saveError).toBeNull();
        expect(editor.createNotificationError).toHaveBeenCalledWith({
            message: 'sw-experience-studio.detail.messageReloadError',
        });

        const second = methods.saveOpenLayout.call(editor, editor.layout.id);
        await flushPromises();
        finishWrite();
        expect(await second).toBe(true);
        expect(service.write.mock.calls[1][0][0].expectedHeadRevisionId).toBe('written-1');
    });
});
