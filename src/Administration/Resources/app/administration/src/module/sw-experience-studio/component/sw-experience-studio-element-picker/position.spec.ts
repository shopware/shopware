import { mount } from '@vue/test-utils';
import pickerComponent from './index';

describe('module/sw-experience-studio/component/sw-experience-studio-element-picker position', () => {
    const computed = (pickerComponent as unknown as { computed: Record<string, (...args: unknown[]) => unknown> }).computed;

    /** @characterization */
    it('opens in the top left corner of its anchor instead of on one of its sides', () => {
        const { middleware } = computed.floatingUiOptions.call({}) as {
            middleware: Array<{ fn: (state: unknown) => { x: number; y: number } }>;
        };

        // Meteor has already put the picker on a side of the anchor: `x` and `y` of the state are that position.
        const position = middleware[0].fn({
            x: 1200,
            y: 64,
            rects: {
                reference: { x: 384, y: 64, width: 1048, height: 828 },
                floating: { x: 0, y: 0, width: 520, height: 600 },
            },
        });

        expect(middleware).toHaveLength(1);
        expect(position).toEqual({ x: 384, y: 64 });
    });

    /** @characterization */
    it.each([
        [
            'a measured anchor',
            300,
            420,
            '300px',
            '420px',
        ],
        [
            'an anchor that is not measured yet',
            0,
            0,
            '',
            '',
        ],
    ])('limits its panel to the size of %s', (_label, anchorWidth, anchorHeight, maxWidth, maxHeight) => {
        const wrapper = mount(pickerComponent, {
            props: { open: true, title: 'Add element', elements: [], anchorElement: document.createElement('div') },
            global: {
                stubs: {
                    'mt-floating-ui': {
                        name: 'mt-floating-ui',
                        template: `<div><slot :reference-element-width="${anchorWidth}" :reference-element-height="${anchorHeight}" /></div>`,
                    },
                    'mt-empty-state': true,
                    'sw-simple-search-field': true,
                    'mt-icon': true,
                },
            },
        });

        try {
            const panel = wrapper.get('.sw-experience-studio-element-picker__panel').element as HTMLElement;

            expect(panel.style.getPropertyValue('--sw-experience-studio-element-picker-max-width')).toBe(maxWidth);
            expect(panel.style.getPropertyValue('--sw-experience-studio-element-picker-max-height')).toBe(maxHeight);
        } finally {
            wrapper.unmount();
        }
    });
});
