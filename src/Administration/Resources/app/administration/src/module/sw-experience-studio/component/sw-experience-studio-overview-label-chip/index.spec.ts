import { mount } from '@vue/test-utils';

const COMPONENT_NAME = 'sw-experience-studio-overview-label-chip';

/**
 * The module registers the component with the next change to its index file. Until then the component has no entry
 * in the import map of `wrapTestComponent`, so the test registers it. It does so through `componentFactory`, because
 * the generator of that map reads each direct call of the register method in `src/`, also in a spec file.
 */
async function buildComponent() {
    const componentFactory = Shopware.Component;

    if (!componentFactory.getComponentRegistry().has(COMPONENT_NAME)) {
        componentFactory.register(
            COMPONENT_NAME,
            () => import('src/module/sw-experience-studio/component/sw-experience-studio-overview-label-chip'),
        );
    }

    return componentFactory.build(COMPONENT_NAME);
}

async function createWrapper(props: Record<string, unknown>) {
    return mount(await buildComponent(), { props });
}

/**
 * A label has a name and a colour, see rule R13 of specs/content/experience-studio/layout-management.md.
 * @behavior
 * @see https://github.com/shopware/shopware/issues/23856
 * @seeException The decision is the spec in specs/content/experience-studio, which the issue tracks.
 */
describe('module/sw-experience-studio/component/sw-experience-studio-overview-label-chip', () => {
    /** @behavior */
    it('shows the name of the label in its colour', async () => {
        const wrapper = await createWrapper({ name: 'Autumn 2026', color: 'orange' });

        expect(wrapper.text()).toBe('Autumn 2026');
        expect(wrapper.classes()).toContain('is--orange');
        expect(wrapper.attributes('title')).toBe('Autumn 2026');
    });

    /** @characterization */
    it('shows only the colour as a dot that assistive technology skips', async () => {
        const wrapper = await createWrapper({ name: 'Autumn 2026', color: 'teal', dot: true });

        expect(wrapper.text()).toBe('');
        expect(wrapper.classes()).toEqual(
            expect.arrayContaining([
                'sw-experience-studio-overview-label-chip--dot',
                'is--teal',
            ]),
        );
        expect(wrapper.attributes('aria-hidden')).toBe('true');
    });

    /** @characterization */
    it('has a medium size', async () => {
        const small = await createWrapper({ name: 'Legal', color: 'grey' });
        const medium = await createWrapper({ name: 'Legal', color: 'grey', size: 'm' });

        expect(small.classes()).not.toContain('sw-experience-studio-overview-label-chip--medium');
        expect(medium.classes()).toContain('sw-experience-studio-overview-label-chip--medium');
    });

    /** @characterization */
    it('shows a colour that the palette does not have as grey', async () => {
        const wrapper = await createWrapper({ name: 'Legal', color: 'blue' });

        expect(wrapper.classes()).toContain('is--grey');
        expect(wrapper.classes()).not.toContain('is--blue');
    });
});
