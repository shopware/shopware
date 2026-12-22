import { mount, RouterLinkStub } from '@vue/test-utils';
import { getExperienceStudioShellStore } from '../../store/experience-studio-shell.store';

async function createWrapper(area: 'overview' | 'single' | 'editor') {
    return mount(await wrapTestComponent('sw-experience-studio-shell', { sync: true }), {
        props: { area },
        slots: { default: '<p class="content">Content</p>' },
        global: {
            stubs: {
                'router-link': RouterLinkStub,
                'mt-icon': true,
                'mt-tooltip': { template: '<span><slot /></span>' },
            },
        },
    });
}

/**
 * The module runs without the navigation of the Administration and has its own main toolbar on the left.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the agreed spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-shell', () => {
    afterEach(() => {
        getExperienceStudioShellStore().$reset();
    });

    const links = (wrapper: Awaited<ReturnType<typeof createWrapper>>) => wrapper.findAllComponents(RouterLinkStub);

    /** @behavior */
    it('navigates between the Overview and the editor and marks the current area', async () => {
        const wrapper = await createWrapper('editor');
        const [overview, , editor] = links(wrapper);

        expect(links(wrapper)).toHaveLength(3);

        expect(overview.props('to')).toEqual({ name: 'sw.experience.studio.index', query: {} });
        expect(editor.props('to')).toEqual({ name: 'sw.experience.studio.editor' });
        expect(overview.attributes('aria-current')).toBeUndefined();
        expect(editor.attributes('aria-current')).toBe('page');
        expect(editor.attributes('aria-label')).toBe('sw-experience-studio.shell.workspaces');
        expect(wrapper.get('.sw-experience-studio-shell__content .content').text()).toBe('Content');
    });

    /** @behavior */
    it('leads back to the Overview as the user left it', async () => {
        getExperienceStudioShellStore().rememberOverviewQuery({ view: 'landing_page', search: 'sale' });

        const wrapper = await createWrapper('editor');

        expect(links(wrapper)[0].props('to')).toEqual({
            name: 'sw.experience.studio.index',
            query: { view: 'landing_page', search: 'sale' },
        });
    });

    /** @characterization */
    it('has an entry for the single editor and marks it while the single editor is open', async () => {
        const wrapper = await createWrapper('single');
        const [overview, single, editor] = links(wrapper);

        expect(single.props('to')).toEqual({ name: 'sw.experience.studio.detail' });
        expect(single.attributes('aria-label')).toBe('sw-experience-studio.shell.singleEditor');
        expect(single.attributes('aria-current')).toBe('page');
        expect(overview.attributes('aria-current')).toBeUndefined();
        expect(editor.attributes('aria-current')).toBeUndefined();
    });
});
