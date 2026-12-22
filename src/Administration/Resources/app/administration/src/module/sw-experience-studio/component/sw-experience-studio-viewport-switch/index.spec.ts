import { mount } from '@vue/test-utils';

const MOBILE = 'sw-experience-studio.detail.toolbar.viewportMobile';
const TABLET = 'sw-experience-studio.detail.toolbar.viewportTablet';
const DESKTOP = 'sw-experience-studio.detail.toolbar.viewportDesktop';

async function createWrapper(props: Record<string, unknown> = {}) {
    return mount(await wrapTestComponent('sw-experience-studio-viewport-switch', { sync: true }), {
        props: { viewport: 'desktop', ...props },
        global: {
            stubs: {
                'sw-experience-studio-icon-button': await wrapTestComponent('sw-experience-studio-icon-button', {
                    sync: true,
                }),
            },
        },
    });
}

function labels(wrapper: Awaited<ReturnType<typeof createWrapper>>, selector = 'button') {
    return wrapper.findAll(selector).map((button) => button.attributes('aria-label'));
}

describe('src/module/sw-experience-studio/component/sw-experience-studio-viewport-switch', () => {
    /** @characterization */
    it('offers the viewports from the smallest to the largest and marks the current one', async () => {
        const wrapper = await createWrapper({ viewport: 'tablet-landscape' });

        expect(wrapper.get('[role="group"]').attributes('aria-label')).toBe(
            'sw-experience-studio.detail.canvas.viewportToolbar',
        );
        expect(labels(wrapper)).toEqual([
            MOBILE,
            TABLET,
            DESKTOP,
        ]);
        expect(labels(wrapper, 'button[aria-pressed="true"]')).toEqual([TABLET]);
    });

    /** @characterization */
    it('emits the viewport the merchant selects', async () => {
        const wrapper = await createWrapper();

        await wrapper.get(`button[aria-label="${MOBILE}"]`).trigger('click');

        expect(wrapper.emitted('change')).toEqual([['mobile']]);
    });

    /** @characterization */
    it('shows a custom viewport and marks none of the viewports', async () => {
        const custom = await createWrapper({ viewport: 'custom' });
        const desktop = await createWrapper();

        expect(custom.get('.sw-experience-studio-viewport-switch__custom').text()).toBe(
            'sw-experience-studio.detail.canvas.customViewport',
        );
        expect(labels(custom, 'button[aria-pressed="true"]')).toEqual([]);
        expect(desktop.find('.sw-experience-studio-viewport-switch__custom').exists()).toBe(false);
    });

    /** @characterization */
    it('disables every viewport while it is disabled', async () => {
        const wrapper = await createWrapper({ disabled: true });

        expect(wrapper.findAll('button').every((button) => button.attributes('disabled') !== undefined)).toBe(true);
    });
});
