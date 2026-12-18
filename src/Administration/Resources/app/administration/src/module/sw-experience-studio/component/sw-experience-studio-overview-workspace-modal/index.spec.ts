/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import 'src/module/sw-experience-studio/store/experience-studio-workspace.store';
import type { ExperienceStudioWorkspaceStore } from 'src/module/sw-experience-studio/store/experience-studio-workspace.store';
import type { ContentWorkspace } from 'src/module/sw-experience-studio/types/workspace.types';
import type { ContentSystemLayoutOverviewWorkspace } from 'src/core/service/api/content-system-layout-overview.api.service';

const css = (element: string) => `.sw-experience-studio-overview-workspace-modal__${element}`;

function workspaceStore(): ExperienceStudioWorkspaceStore {
    return Shopware.Store.get('experienceStudioWorkspace');
}

async function createWrapper(
    create: (name: string) => Promise<ContentWorkspace>,
    layoutIds?: string[],
    workspace?: ContentSystemLayoutOverviewWorkspace,
) {
    const createSpy = jest.spyOn(workspaceStore(), 'create').mockImplementation(create);
    const props = { ...(layoutIds === undefined ? {} : { layoutIds }), ...(workspace === undefined ? {} : { workspace }) };

    const wrapper = mount(await wrapTestComponent('sw-experience-studio-overview-workspace-modal', { sync: true }), {
        props,
        global: {
            stubs: {
                'mt-modal-root': {
                    emits: ['change'],
                    template: '<div><button class="modal-dismiss" @click="$emit(\'change\', false)"></button><slot /></div>',
                },
                'mt-modal': {
                    props: ['title'],
                    template: '<div><h2 class="modal-title">{{ title }}</h2><slot /><slot name="footer" /></div>',
                },
                'mt-banner': { template: '<p><slot /></p>' },
                'mt-button': {
                    props: ['disabled'],
                    template: '<button type="button" :disabled="disabled"><slot /></button>',
                },
                'mt-text-field': {
                    inheritAttrs: false,
                    props: [
                        'modelValue',
                        'error',
                    ],
                    emits: ['update:modelValue'],
                    template: `<label v-bind="$attrs">
                            <input :value="modelValue" @input="$emit('update:modelValue', $event.target.value)">
                            <span v-if="error" class="field-error">{{ error.detail }}</span>
                        </label>`,
                },
            },
        },
    });

    const enterName = async (name: string): Promise<void> => {
        await wrapper.get<HTMLInputElement>(`${css('name')} input`).setValue(name);
    };
    const canSave = () => wrapper.get(css('save')).attributes('disabled') === undefined;
    const save = async (): Promise<void> => {
        await wrapper.get(css('save')).trigger('click');
        await flushPromises();
    };

    return { wrapper, createSpy, enterName, canSave, save };
}

const heroIdeas: ContentSystemLayoutOverviewWorkspace = {
    id: 'hero',
    name: 'Hero ideas',
    itemCount: 1,
    createdAt: '2026-11-20T08:00:00.000+00:00',
    createdBy: null,
};

/**
 * The merchant creates an empty workspace in the Overview, or one with the selected items, and renames a workspace,
 * see rules R5 and R6 of specs/content/experience-studio/layout-workspaces.md.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-overview-workspace-modal', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('creates an empty workspace with the trimmed name and hands its id on', async () => {
        const view = await createWrapper((name) => Promise.resolve({ id: 'spring', name } as ContentWorkspace));

        await view.enterName('  Spring collection 2027  ');
        await view.save();

        expect(view.createSpy).toHaveBeenCalledWith('Spring collection 2027', []);
        expect(view.wrapper.emitted('created')).toEqual([['spring']]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('creates the workspace with the selected items', async () => {
        const view = await createWrapper(
            (name) => Promise.resolve({ id: 'service', name } as ContentWorkspace),
            [
                'colour-family',
                'inspiration',
            ],
        );

        await view.enterName('Service pages');
        await view.save();

        expect(view.createSpy).toHaveBeenCalledWith('Service pages', [
            'colour-family',
            'inspiration',
        ]);
        expect(view.wrapper.emitted('created')).toEqual([['service']]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('does not accept a blank name or one with more than 255 characters, and tells why', async () => {
        const view = await createWrapper(() => Promise.reject(new Error('not called')));

        expect(view.canSave()).toBe(false);

        await view.enterName('   ');

        expect(view.canSave()).toBe(false);

        await view.enterName('a'.repeat(256));

        expect(view.canSave()).toBe(false);
        expect(view.wrapper.get('.field-error').text()).toBe('sw-experience-studio.overview.workspace.modal.nameTooLong');

        await view.enterName('a'.repeat(255));

        expect(view.canSave()).toBe(true);
        expect(view.createSpy).not.toHaveBeenCalled();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('stays open and tells the merchant when the workspace could not be created', async () => {
        const view = await createWrapper(() => Promise.reject(new Error('failed')));

        await view.enterName('Spring collection 2027');
        await view.save();

        expect(view.wrapper.get(css('save-error')).text()).toBe('sw-experience-studio.overview.workspace.modal.failed');
        expect(view.wrapper.emitted('created')).toBeUndefined();
        expect(view.wrapper.emitted('close')).toBeUndefined();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('closes without creating anything when the merchant cancels', async () => {
        const view = await createWrapper(() => Promise.reject(new Error('not called')));

        await view.enterName('Spring collection 2027');
        await view.wrapper.get(css('cancel')).trigger('click');

        expect(view.wrapper.emitted('close')).toHaveLength(1);
        expect(view.createSpy).not.toHaveBeenCalled();
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('renames the workspace to the trimmed name and hands its id on', async () => {
        const renameSpy = jest.spyOn(workspaceStore(), 'rename').mockResolvedValue();
        const view = await createWrapper(() => Promise.reject(new Error('not called')), undefined, heroIdeas);

        expect(view.wrapper.get('.modal-title').text()).toBe('sw-experience-studio.overview.workspace.modal.titleRename');
        expect(view.wrapper.get<HTMLInputElement>(`${css('name')} input`).element.value).toBe('Hero ideas');
        expect(view.wrapper.get(css('save')).text()).toBe('global.default.save');

        await view.enterName('  Hero ideas 2027 ');
        await view.save();

        expect(renameSpy).toHaveBeenCalledWith('hero', 'Hero ideas 2027');
        expect(view.createSpy).not.toHaveBeenCalled();
        expect(view.wrapper.emitted('renamed')).toEqual([['hero']]);
    });

    /**
     * @behavior
     * @see https://github.com/shopware/shopware/issues/23856
     * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
     */
    it('stays open and tells the merchant when the workspace could not be renamed', async () => {
        jest.spyOn(workspaceStore(), 'rename').mockRejectedValue(new Error('failed'));
        const view = await createWrapper(() => Promise.reject(new Error('not called')), undefined, heroIdeas);

        await view.enterName('Hero ideas 2027');
        await view.save();

        expect(view.wrapper.get(css('save-error')).text()).toBe(
            'sw-experience-studio.overview.workspace.modal.renameFailed',
        );
        expect(view.wrapper.emitted('renamed')).toBeUndefined();
        expect(view.wrapper.emitted('close')).toBeUndefined();
    });
});
