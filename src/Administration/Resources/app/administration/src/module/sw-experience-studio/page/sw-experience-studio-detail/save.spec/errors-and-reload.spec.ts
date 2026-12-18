import type { ContentElementNode } from 'src/core/service/content-element.types';
import { computed, createEditor, methods, missingMedia } from './fixtures';

describe('workspace layout save errors and reload', () => {
    it('keeps the API error detail on the layout when saving is refused', async () => {
        const editor = createEditor([{ id: 'image', component: 'Sw:Media:Image', properties: {} }]);
        const authored = methods.serializeLayoutState.call(editor, editor.layout);
        editor.layoutRepository.save.mockRejectedValue({
            response: { data: { errors: [{ detail: 'Required property "media" has no value.' }] } },
        });
        editor.draftMutationService().diagnose.mockResolvedValue({ diagnostics: { violations: [missingMedia] } });

        expect(await methods.saveOpenLayout.call(editor, 'layout-1')).toBe(false);

        expect(editor.openLayouts[0].saveError).toBe('Required property "media" has no value.');
        expect(editor.openLayouts[0].isSaving).toBe(false);
        expect(editor.openLayouts[0].isNew).toBe(true);
        expect(editor.layout.isNew()).toBe(true);
        expect(editor.layoutRepository.get).not.toHaveBeenCalled();
        expect(methods.serializeLayoutState.call(editor, editor.layout)).toBe(authored);
        expect(editor.draftMutationService().diagnose).toHaveBeenCalledWith({
            layout: [{ id: 'image', component: 'Sw:Media:Image', properties: {} }],
            rootAssociations: ['manufacturer.media'],
            rootSource: 'category',
        });
        expect(editor.showDiagnostics).toBe(true);
        expect(computed.selectedElementViolations.call(editor)).toEqual([missingMedia]);
    });

    it('uses the generic error when the rejection carries no API detail', async () => {
        const editor = createEditor();
        editor.layoutRepository.save.mockRejectedValue(new Error('Network down'));

        expect(await methods.saveOpenLayout.call(editor, 'layout-1')).toBe(false);

        expect(editor.openLayouts[0].saveError).toBe('sw-experience-studio.detail.messageSaveError');
        expect(editor.openLayouts[0].isSaving).toBe(false);
    });

    it('clears the failed-save field highlights after a successful retry', async () => {
        const editor = createEditor([{ id: 'image', component: 'Sw:Media:Image', properties: {} }]);
        editor.layoutRepository.save.mockRejectedValueOnce(new Error('Save refused'));
        editor.draftMutationService().diagnose.mockResolvedValue({ diagnostics: { violations: [missingMedia] } });
        expect(await methods.saveOpenLayout.call(editor, editor.layout.id)).toBe(false);
        expect(computed.selectedElementViolations.call(editor)).toEqual([missingMedia]);

        expect(await methods.saveOpenLayout.call(editor, editor.layout.id)).toBe(true);

        expect(editor.showDiagnostics).toBe(false);
        expect(computed.selectedElementViolations.call(editor)).toEqual([]);
        expect(editor.openLayouts[0].saveError).toBeNull();
        expect(editor.draftMutationService().diagnose).toHaveBeenCalledTimes(1);
    });

    it.each([false, true])(
        'keeps the active layout diagnostics visible=%s when another layout fails to save',
        async (visible) => {
            const editor = createEditor([{ id: 'image', component: 'Sw:Media:Image', properties: {} }]);
            editor.layoutRepository.save.mockRejectedValue(new Error('Save refused'));
            editor.draftMutationService().diagnose.mockResolvedValue({ diagnostics: { violations: [missingMedia] } });
            const saving = methods.saveOpenLayout.call(editor, editor.layout.id);
            const active = createEditor().layout;
            Object.assign(active, { id: 'other-layout', rootSource: 'product' });
            editor.layout = active;
            editor.activeLayoutId = active.id;
            const activeDiagnostics = [{ ...missingMedia, elementId: 'other-image' }];
            editor.diagnostics = activeDiagnostics;
            editor.showDiagnostics = visible;
            editor.diagnoseRequestSequence = 7;
            editor.latestDiagnoseRequestId = 7;

            expect(await saving).toBe(false);

            expect(editor.draftMutationService().diagnose).toHaveBeenCalledWith({
                layout: [{ id: 'image', component: 'Sw:Media:Image', properties: {} }],
                rootAssociations: ['manufacturer.media'],
                rootSource: 'category',
            });
            expect(editor.layout).toBe(active);
            expect(editor.diagnostics).toBe(activeDiagnostics);
            expect(editor.showDiagnostics).toBe(visible);
            expect(editor.latestDiagnoseRequestId).toBe(7);
            expect(editor.openLayouts[0].saveError).toBe('sw-experience-studio.detail.messageSaveError');
        },
    );

    it('does not apply a failed-save diagnosis after the active layout changes', async () => {
        const editor = createEditor([{ id: 'image', component: 'Sw:Media:Image', properties: {} }]);
        editor.layoutRepository.save.mockRejectedValue(new Error('Save refused'));
        let finishDiagnosis!: () => void;
        editor.draftMutationService().diagnose.mockImplementation(
            () =>
                new Promise((resolve) => {
                    finishDiagnosis = () => resolve({ diagnostics: { violations: [missingMedia] } });
                }),
        );
        const saving = methods.saveOpenLayout.call(editor, editor.layout.id);
        await flushPromises();
        expect(editor.draftMutationService().diagnose).toHaveBeenCalledTimes(1);
        const active = createEditor().layout;
        Object.assign(active, { id: 'other-layout' });
        editor.layout = active;
        editor.activeLayoutId = active.id;
        const activeDiagnostics = [{ ...missingMedia, elementId: 'other-image' }];
        editor.diagnostics = activeDiagnostics;
        finishDiagnosis();

        expect(await saving).toBe(false);
        expect(editor.diagnostics).toBe(activeDiagnostics);
        expect(editor.showDiagnostics).toBe(false);
        expect(editor.createNotificationError).not.toHaveBeenCalled();
    });

    it('retains the saved snapshot when the subsequent reload fails', async () => {
        const editor = createEditor();
        editor.layoutRepository.get.mockRejectedValue(new Error('Network down'));

        expect(await methods.saveOpenLayout.call(editor, 'layout-1')).toBe(true);

        expect(editor.layoutRepository.save).toHaveBeenCalledTimes(1);
        expect(editor.openLayouts[0].isNew).toBe(false);
        expect(editor.openLayouts[0].savedState).toBe(
            JSON.stringify({ name: 'Layout', rootSource: 'category', layout: [], rootAssociations: ['manufacturer.media'] }),
        );
        expect(editor.openLayouts[0].isSaving).toBe(false);
        expect(editor.openLayouts[0].saveError).toBeNull();
        expect(editor.openLayouts[0].isNew).toBe(false);
        expect(editor.createNotificationError).toHaveBeenCalledWith({
            message: 'sw-experience-studio.detail.messageReloadError',
        });
    });

    it('adopts the server-canonical layout after saving without client-side normalization', async () => {
        const authoredElement: ContentElementNode = {
            component: 'Sw:Filter:Panel',
            style: { 'col-span': 6 },
            id: 'element-1',
            properties: { visibleFilterCount: 5 },
        };
        const canonicalElement: ContentElementNode = {
            id: 'element-1',
            component: 'Sw:Filter:Panel',
            properties: { visibleFilterCount: 5, showLayoutSwitch: true },
            style: { 'col-span': { xs: 6, sm: 6, md: 6, lg: 6, xl: 6, xxl: 6 } },
        };
        const editor = createEditor([authoredElement]);
        const reloaded = { ...editor.layout, layout: [canonicalElement] };
        editor.layoutRepository.get.mockResolvedValue(reloaded);

        expect(await methods.saveOpenLayout.call(editor, 'layout-1')).toBe(true);

        expect(editor.layoutRepository.save).toHaveBeenCalledWith(expect.objectContaining({ layout: [authoredElement] }));
        expect(editor.layout).toBe(reloaded);
        expect(editor.openLayouts[0].layout).toBe(reloaded);
        expect(editor.layout.layout[0]).toBe(canonicalElement);
        expect(editor.openLayouts[0].savedState).toBe(
            JSON.stringify({
                name: reloaded.name,
                rootSource: reloaded.rootSource,
                layout: [canonicalElement],
                rootAssociations: reloaded.rootAssociations,
            }),
        );
    });

    it('keeps a pending rename and canonical elements on the originating layout after switching layouts', async () => {
        const editor = createEditor([{ id: 'text', component: 'Sw:Content:Text', properties: {} }]);
        const openLayout = editor.openLayouts[0];
        const canonicalElements = [{ id: 'text', component: 'Sw:Content:Text', properties: { text: 'Default' } }];
        const reloaded = { ...editor.layout, layout: canonicalElements };
        let finishReload!: () => void;
        editor.layoutRepository.get.mockImplementation(
            () =>
                new Promise((resolve) => {
                    finishReload = () => resolve(reloaded);
                }),
        );

        const saving = methods.saveOpenLayout.call(editor, openLayout.id);
        await flushPromises();
        editor.layout.name = 'Pending name';
        const otherLayout = createEditor().layout;
        Object.assign(otherLayout, { id: 'layout-2' });
        editor.activeLayoutId = otherLayout.id;
        editor.layout = otherLayout;
        finishReload();

        expect(await saving).toBe(true);
        expect(editor.layout).toBe(otherLayout);
        expect(openLayout.layout.name).toBe('Pending name');
        expect(openLayout.layout.layout).toBe(canonicalElements);
        expect(JSON.parse(openLayout.savedState)).toEqual({
            name: 'Layout',
            rootSource: 'category',
            layout: canonicalElements,
            rootAssociations: ['manufacturer.media'],
        });
        expect(methods.isLayoutDirty.call(editor, openLayout)).toBe(true);
    });

    /** @characterization */
    it('keeps root associations changed while the save is reloading on the reloaded layout and marks it dirty', async () => {
        const editor = createEditor([{ id: 'text', component: 'Sw:Content:Text', properties: {} }]);
        const openLayout = editor.openLayouts[0];
        const reloaded = { ...editor.layout };
        let finishReload!: () => void;
        editor.layoutRepository.get.mockImplementation(
            () =>
                new Promise((resolve) => {
                    finishReload = () => resolve(reloaded);
                }),
        );

        const saving = methods.saveOpenLayout.call(editor, openLayout.id);
        await flushPromises();
        editor.layout.rootAssociations = ['cover'];
        finishReload();

        expect(await saving).toBe(true);
        expect(openLayout.layout).toBe(reloaded);
        expect(openLayout.layout.rootAssociations).toEqual(['cover']);
        expect(JSON.parse(openLayout.savedState)).toMatchObject({ rootAssociations: ['manufacturer.media'] });
        expect(methods.isLayoutDirty.call(editor, openLayout)).toBe(true);
    });
});
