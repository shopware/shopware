/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';
import type {
    ContentSystemLayoutOverviewSavedView,
    ContentSystemLayoutOverviewSavedViewState,
} from 'src/core/service/api/content-system-layout-overview-view.api.service';

const COMPONENT_NAME = 'sw-experience-studio-overview-saved-view-modal';

const offlinePages: ContentSystemLayoutOverviewSavedViewState = {
    baseView: 'all',
    filter: { kinds: ['landing_page'], statuses: [], recent: false, unused: true },
    sort: { field: 'name', direction: 'asc' },
    columns: [
        'status',
        'lastEdit',
        'usage',
        'kind',
        'created',
    ],
};

const autumnCampaign: ContentSystemLayoutOverviewSavedView = {
    id: 'view-1',
    name: 'Autumn campaign',
    shared: true,
    isOwner: true,
    state: offlinePages,
    createdAt: '2026-12-10T09:30:00+00:00',
    updatedAt: null,
};

const textFieldStub = {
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
};

const switchStub = {
    inheritAttrs: false,
    props: ['modelValue'],
    emits: ['update:modelValue'],
    template: `<input v-bind="$attrs" type="checkbox" :checked="modelValue" @change="$emit('update:modelValue', $event.target.checked)">`,
};

const EDITOR = [
    'experience_studio.viewer',
    'experience_studio.editor',
];

async function createWrapper(
    props: {
        view?: ContentSystemLayoutOverviewSavedView | null;
        state?: ContentSystemLayoutOverviewSavedViewState | null;
    },
    privileges: string[] = EDITOR,
) {
    const viewService = {
        createView: jest.fn((payload: { name: string; shared: boolean }) => {
            return Promise.resolve({ ...autumnCampaign, id: 'new-view', name: payload.name, shared: payload.shared });
        }),
        updateView: jest.fn((_viewId: string, payload: Partial<ContentSystemLayoutOverviewSavedView>) => {
            return Promise.resolve({ ...autumnCampaign, ...payload });
        }),
    };

    jest.spyOn(Shopware, 'Service').mockImplementation(((name: string) => {
        return { contentSystemLayoutOverviewViewService: viewService }[name];
    }) as never);

    // Until the module registers the component, the import map of wrapTestComponent does not know it.
    if (!Shopware.Component.getComponentRegistry().has(COMPONENT_NAME)) {
        // eslint-disable-next-line sw-deprecation-rules/private-feature-declarations -- the component is private, see its doc comment
        Shopware.Component.register(COMPONENT_NAME, () => import('./index'));
    }

    const wrapper = mount(await Shopware.Component.build(COMPONENT_NAME), {
        props,
        global: {
            provide: { acl: { can: (privilege: string) => privileges.includes(privilege) } },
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
                'mt-text': { template: '<p><slot /></p>' },
                'mt-button': {
                    props: ['disabled'],
                    template: '<button type="button" :disabled="disabled"><slot /></button>',
                },
                'mt-text-field': textFieldStub,
                'mt-switch': switchStub,
            },
        },
    });

    await flushPromises();

    const css = (element: string) => `.sw-experience-studio-overview-saved-view-modal__${element}`;
    const nameInput = () => wrapper.get<HTMLInputElement>(`${css('name')} input`);
    const sharedSwitch = () => wrapper.get<HTMLInputElement>(css('shared'));
    const enterName = async (value: string): Promise<void> => {
        await nameInput().setValue(value);
    };
    const setShared = async (value: boolean): Promise<void> => {
        await sharedSwitch().setValue(value);
    };
    const canSave = () => wrapper.get(css('save')).attributes('disabled') === undefined;
    const save = async (): Promise<void> => {
        await wrapper.get(css('save')).trigger('click');
        await flushPromises();
    };

    return { wrapper, viewService, css, nameInput, sharedSwitch, enterName, setShared, canSave, save };
}

/**
 * The dialog of a saved view, see rules R13 and R15 of specs/content/experience-studio/layout-overview.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-overview-saved-view-modal', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    /** @behavior */
    it('saves the filters, the sort order and the columns as a personal view with a name @spec:ES-OVERVIEW-018', async () => {
        const modal = await createWrapper({ state: offlinePages });

        expect(modal.wrapper.get('.modal-title').text()).toBe('sw-experience-studio.overview.savedView.modal.titleCreate');
        expect(modal.sharedSwitch().element.checked).toBe(false);
        expect(modal.wrapper.get(modal.css('hint')).text()).toBe(
            'sw-experience-studio.overview.savedView.modal.personalHint',
        );

        await modal.enterName('  Offline pages ');
        await modal.save();

        expect(modal.viewService.createView).toHaveBeenCalledWith({
            name: 'Offline pages',
            shared: false,
            state: offlinePages,
        });
        expect(modal.wrapper.emitted('saved')).toEqual([
            [expect.objectContaining({ id: 'new-view', name: 'Offline pages' })],
        ]);
    });

    /** @behavior */
    it('saves a view that all users see when the merchant shares it', async () => {
        const modal = await createWrapper({ state: offlinePages });

        await modal.enterName('Autumn campaign');
        await modal.setShared(true);

        expect(modal.wrapper.get(modal.css('hint')).text()).toBe('sw-experience-studio.overview.savedView.modal.sharedHint');

        await modal.save();

        expect(modal.viewService.createView).toHaveBeenCalledWith({
            name: 'Autumn campaign',
            shared: true,
            state: offlinePages,
        });
    });

    /**
     * The dialog half of the example; the specs of the server test that it rejects a shared view of such a user.
     * @behavior
     */
    it('offers no sharing to a user with only the view permission and saves a personal view @spec:ES-OVERVIEW-047', async () => {
        const modal = await createWrapper({ state: offlinePages }, ['experience_studio.viewer']);

        expect(modal.wrapper.find(modal.css('shared')).exists()).toBe(false);
        expect(modal.wrapper.get(modal.css('hint')).text()).toBe(
            'sw-experience-studio.overview.savedView.modal.personalHint',
        );

        await modal.enterName('My pages');
        await modal.save();

        expect(modal.viewService.createView).toHaveBeenCalledWith({
            name: 'My pages',
            shared: false,
            state: offlinePages,
        });
        expect(modal.wrapper.emitted('saved')).toEqual([
            [expect.objectContaining({ name: 'My pages', shared: false })],
        ]);
    });

    /** @behavior */
    it('offers no sharing to a user with only the view permission who renames a view', async () => {
        const modal = await createWrapper({ view: autumnCampaign }, ['experience_studio.viewer']);

        expect(modal.wrapper.find(modal.css('shared')).exists()).toBe(false);

        await modal.enterName('Autumn 2026');
        await modal.save();

        expect(modal.viewService.updateView).toHaveBeenCalledWith('view-1', { name: 'Autumn 2026' });
    });

    /** @behavior */
    it.each([
        ['no name', ''],
        ['only spaces', '   '],
        ['more than 255 characters', 'a'.repeat(256)],
    ])('does not save a view with %s', async (_case, name) => {
        const modal = await createWrapper({ state: offlinePages });

        await modal.enterName(name);

        expect(modal.canSave()).toBe(false);

        await modal.wrapper.get(modal.css('form')).trigger('submit');
        await flushPromises();

        expect(modal.viewService.createView).not.toHaveBeenCalled();
        expect(modal.wrapper.emitted('saved')).toBeUndefined();
    });

    /** @characterization */
    it('tells that a name is too long, and accepts 255 characters', async () => {
        const modal = await createWrapper({ state: offlinePages });

        await modal.enterName('a'.repeat(256));

        expect(modal.wrapper.get('.field-error').text()).toBe('sw-experience-studio.overview.savedView.modal.nameTooLong');

        await modal.enterName('a'.repeat(255));

        expect(modal.wrapper.find('.field-error').exists()).toBe(false);
        expect(modal.canSave()).toBe(true);
    });

    /** @characterization */
    it('saves when the merchant confirms the name with the enter key', async () => {
        const modal = await createWrapper({ state: offlinePages });

        await modal.enterName('Offline pages');
        await modal.wrapper.get(modal.css('form')).trigger('submit');
        await flushPromises();

        expect(modal.viewService.createView).toHaveBeenCalledTimes(1);
    });

    /** @characterization */
    it('does not save a new view without the state of the Overview', async () => {
        const modal = await createWrapper({});

        await modal.enterName('Offline pages');

        expect(modal.canSave()).toBe(false);
    });

    /** @behavior */
    it('renames a view of the merchant and keeps what it stores @spec:ES-OVERVIEW-019', async () => {
        const modal = await createWrapper({ view: autumnCampaign });

        expect(modal.wrapper.get('.modal-title').text()).toBe('sw-experience-studio.overview.savedView.modal.titleEdit');
        expect(modal.nameInput().element.value).toBe('Autumn campaign');
        expect(modal.sharedSwitch().element.checked).toBe(true);

        await modal.enterName('Autumn 2026');
        await modal.save();

        expect(modal.viewService.updateView).toHaveBeenCalledWith('view-1', { name: 'Autumn 2026' });
        expect(modal.viewService.createView).not.toHaveBeenCalled();
        expect(modal.wrapper.emitted('saved')).toEqual([[{ ...autumnCampaign, name: 'Autumn 2026' }]]);
    });

    /** @behavior */
    it('makes a shared view of the merchant personal again @spec:ES-OVERVIEW-019', async () => {
        const modal = await createWrapper({ view: autumnCampaign });

        await modal.setShared(false);
        await modal.save();

        expect(modal.viewService.updateView).toHaveBeenCalledWith('view-1', { shared: false });
        expect(modal.wrapper.emitted('saved')).toEqual([[{ ...autumnCampaign, shared: false }]]);
    });

    /** @characterization */
    it('closes without a request when the merchant changed nothing of a view', async () => {
        const modal = await createWrapper({ view: autumnCampaign });

        await modal.save();

        expect(modal.viewService.updateView).not.toHaveBeenCalled();
        expect(modal.wrapper.emitted('saved')).toBeUndefined();
        expect(modal.wrapper.emitted('close')).toHaveLength(1);
    });

    /** @behavior */
    it('tells which view it could not save and stays open', async () => {
        const modal = await createWrapper({ view: autumnCampaign });
        modal.viewService.updateView.mockRejectedValueOnce(new Error('CONTENT_SYSTEM__LAYOUT_OVERVIEW_VIEW_NOT_OWNED'));

        await modal.enterName('Mine now');
        await modal.save();

        expect(modal.wrapper.get(modal.css('save-error')).text()).toBe(
            'sw-experience-studio.overview.savedView.modal.error.failed',
        );
        expect(modal.wrapper.emitted('saved')).toBeUndefined();
        expect(modal.wrapper.emitted('close')).toBeUndefined();
    });

    /** @behavior */
    it('tells the merchant to delete a view first when the user saved the most views a user may save', async () => {
        const modal = await createWrapper({ state: offlinePages });
        modal.viewService.createView.mockRejectedValueOnce({
            response: { data: { errors: [{ code: 'CONTENT_SYSTEM__LAYOUT_OVERVIEW_VIEW_LIMIT_REACHED' }] } },
        });

        await modal.enterName('Offline pages');
        await modal.save();

        expect(modal.wrapper.get(modal.css('save-error')).text()).toBe(
            'sw-experience-studio.overview.savedView.modal.error.limitReached',
        );
        expect(modal.wrapper.emitted('saved')).toBeUndefined();
        expect(modal.wrapper.emitted('close')).toBeUndefined();
    });

    /** @characterization */
    it('closes without saving when the merchant cancels or dismisses the dialog', async () => {
        const modal = await createWrapper({ state: offlinePages });

        await modal.enterName('Offline pages');
        await modal.wrapper.get(modal.css('cancel')).trigger('click');
        await modal.wrapper.get('.modal-dismiss').trigger('click');

        expect(modal.viewService.createView).not.toHaveBeenCalled();
        expect(modal.wrapper.emitted('close')).toHaveLength(2);
    });
});
