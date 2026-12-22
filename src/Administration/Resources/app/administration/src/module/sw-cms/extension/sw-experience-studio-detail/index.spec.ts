/**
 * @sw-package discovery
 */
import type { ContentElementNode } from 'src/core/service/content-element.types';

type Config = {
    provide: () => Record<string, unknown>;
    methods: Record<string, (this: unknown, ...args: unknown[]) => unknown>;
};

async function loadOverride(): Promise<Config> {
    const override = jest.spyOn(Shopware.Component, 'override');
    await import('./index');

    return override.mock.calls.find(
        ([componentName]) => componentName === 'sw-experience-studio-detail',
    )?.[1] as unknown as Config;
}

describe('module/sw-cms/extension/sw-experience-studio-detail', () => {
    let config: Config;

    beforeAll(async () => {
        config = await loadOverride();
    });
    const migrated: ContentElementNode[] = [{ id: 'a', component: 'Sw:Grid:Container' }];

    function createEditor(createsLayout: boolean) {
        const editor = {
            openLayouts: [{ layout: { layout: [{ id: 'other', component: 'Sw:Content:Text' }] } }],
            diagnoseLayout: jest.fn(() => Promise.resolve()),
            $super: jest.fn(() => {
                if (createsLayout) {
                    editor.openLayouts.push({ layout: { layout: [] } });
                }
            }),
        };

        return editor;
    }

    /**
     * @regression
     * @see https://github.com/shopware/shopware/pull/24349#discussion_r4976941298
     */
    it('lets the creation wizard offer starting from an old CMS page', () => {
        expect(config.provide()).toEqual({ canOpenMigratedLayout: true });
    });

    /** @characterization */
    it('opens the layout the wizard created with the migrated tree', () => {
        const editor = createEditor(true);
        const payload = { name: 'Listing', type: 'category', layout: migrated };

        config.methods.onCreateWizardComplete.call(editor, payload);

        expect(editor.$super).toHaveBeenCalledWith('onCreateWizardComplete', payload);
        expect(editor.openLayouts[1].layout.layout).toBe(migrated);
        expect(editor.diagnoseLayout).toHaveBeenCalledTimes(1);
        expect(editor.openLayouts[0].layout.layout).toEqual([{ id: 'other', component: 'Sw:Content:Text' }]);
    });

    /** @characterization */
    it('leaves a blank layout empty', () => {
        const editor = createEditor(true);

        config.methods.onCreateWizardComplete.call(editor, { name: 'Blank', type: 'category' });

        expect(editor.openLayouts[1].layout.layout).toEqual([]);
        expect(editor.diagnoseLayout).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('changes no open layout when the wizard created none', () => {
        const editor = createEditor(false);

        config.methods.onCreateWizardComplete.call(editor, { name: 'Listing', type: 'category', layout: migrated });

        expect(editor.openLayouts).toEqual([{ layout: { layout: [{ id: 'other', component: 'Sw:Content:Text' }] } }]);
    });
});
