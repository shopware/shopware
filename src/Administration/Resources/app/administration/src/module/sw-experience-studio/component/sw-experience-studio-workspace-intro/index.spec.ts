/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';

describe('module/sw-experience-studio/component/sw-experience-studio-workspace-intro', () => {
    let wrapper: Awaited<ReturnType<typeof createWrapper>>;
    let allowedRoles: string[];

    async function createWrapper() {
        const intro = mount(await wrapTestComponent('sw-experience-studio-workspace-intro', { sync: true }), {
            global: {
                mocks: { $t: (key: string) => key },
            },
        });
        await flushPromises();

        return intro;
    }

    beforeEach(() => {
        allowedRoles = ['experience_studio.viewer', 'experience_studio.editor'];
        jest.spyOn(Shopware.Service('acl'), 'can').mockImplementation((key) => !key || allowedRoles.includes(key));
    });

    afterEach(() => {
        wrapper?.unmount();
        jest.restoreAllMocks();
    });

    /** @characterization */
    it('says what a workspace is for', async () => {
        wrapper = await createWrapper();

        const title = wrapper.get('.sw-experience-studio-workspace-intro__title');
        expect(title.text()).toBe('sw-experience-studio.workspace.intro.title');
        expect(wrapper.attributes('aria-labelledby')).toBe(title.attributes('id'));
        expect(wrapper.get('.sw-experience-studio-workspace-intro__description').text()).toBe(
            'sw-experience-studio.workspace.intro.description',
        );
        expect(wrapper.findAll('.sw-experience-studio-workspace-intro__point').map((point) => point.text())).toEqual([
            'sw-experience-studio.workspace.intro.pointEdit',
            'sw-experience-studio.workspace.intro.pointReview',
            'sw-experience-studio.workspace.intro.pointPublish',
        ]);
    });

    /** @characterization */
    it('keeps its drawing from assistive technology', async () => {
        wrapper = await createWrapper();

        const art = wrapper.get('.sw-experience-studio-workspace-intro__art');
        expect(art.attributes('aria-hidden')).toBe('true');
        expect(art.findAll('.sw-experience-studio-workspace-intro__page')).toHaveLength(3);
    });

    /** @characterization */
    it('asks for a new workspace', async () => {
        wrapper = await createWrapper();

        const button = wrapper.get('.sw-experience-studio-workspace-intro__create');
        expect(button.text()).toBe('sw-experience-studio.workspace.manager.create');
        await button.trigger('click');

        expect(wrapper.emitted('create')).toHaveLength(1);
    });

    /** @characterization */
    it('offers no new workspace to a user who cannot change workspaces', async () => {
        allowedRoles = ['experience_studio.viewer'];
        wrapper = await createWrapper();

        expect(wrapper.find('.sw-experience-studio-workspace-intro__create').exists()).toBe(false);
        expect(wrapper.get('.sw-experience-studio-workspace-intro__title').text()).toBe(
            'sw-experience-studio.workspace.intro.title',
        );
    });
});
