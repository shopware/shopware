import type { ContentElementNode } from 'src/core/service/content-element.types';
import type { ContentSystemViolation } from 'src/core/service/api/content-system-layout-draft-mutation.api.service';
import { createContentLayoutRepository } from '../../../util/content-layout-repository.util';
import detailComponent from '../index';

/** @private @sw-package discovery */
export const methods = (detailComponent as unknown as { methods: Record<string, (...args: unknown[]) => unknown> }).methods;
/** @private @sw-package discovery */
export const computed = (detailComponent as unknown as { computed: Record<string, (...args: unknown[]) => unknown> })
    .computed;
/** @private @sw-package discovery */
export const missingMedia: ContentSystemViolation = {
    code: 'missing_required_property',
    scope: 'intrinsic',
    severity: 'error',
    elementId: 'image',
    key: 'media',
    message: 'Required property "media" has no value.',
    candidates: [],
};

/** @private @sw-package discovery */
export function createEditor(elements: ContentElementNode[] = []) {
    const repository = createContentLayoutRepository(
        Shopware.Service('repositoryFactory').create('content_layout'),
        Shopware.Service('contentSystemLayoutWriteService'),
    );
    const layout = Object.assign(repository.create(Shopware.Context.api), {
        id: 'layout-1',
        name: 'Layout',
        rootSource: 'category',
        layout: elements,
        rootAssociations: ['manufacturer.media'],
    });
    const diagnose = jest.fn().mockResolvedValue({ diagnostics: { violations: [] } });
    return {
        layout,
        activeLayoutId: layout.id,
        frames: [],
        clearInvalidFrameSelections: methods.clearInvalidFrameSelections,
        allowSave: true,
        selectedElementId: elements[0]?.id ?? null,
        diagnostics: [] as ContentSystemViolation[],
        showDiagnostics: false,
        diagnoseTimeoutId: null as number | null,
        diagnoseRequestSequence: 0,
        latestDiagnoseRequestId: 0,
        openLayouts: [
            { id: layout.id, layout, savedState: '', isNew: true, isSaving: false, saveError: null, hasConflict: false },
        ],
        layoutLoadCriteria: {},
        layoutRepository: {
            save: jest.fn().mockResolvedValue(undefined),
            get: jest.fn().mockResolvedValue(layout),
        },
        serializeLayoutState: methods.serializeLayoutState,
        getLayoutRootSource: (value: typeof layout) => value.rootSource,
        extractApiErrorDetail: methods.extractApiErrorDetail,
        isLayoutVersionConflict: methods.isLayoutVersionConflict,
        loadCurrentLayout: methods.loadCurrentLayout,
        reloadSavedLayout: methods.reloadSavedLayout,
        diagnoseLayout: jest.fn(methods.diagnoseLayout),
        draftMutationService: () => ({ diagnose }),
        createNotificationError: jest.fn(),
        $t: (key: string) => key,
    };
}
