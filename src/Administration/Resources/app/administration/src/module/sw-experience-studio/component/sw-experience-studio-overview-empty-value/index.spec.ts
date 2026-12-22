/**
 * @sw-package discovery
 */
import { mount } from '@vue/test-utils';

describe('module/sw-experience-studio/component/sw-experience-studio-overview-empty-value', () => {
    /**
     * The sign is for the eye, the word for a screen reader.
     * @characterization
     */
    it('shows a sign that a screen reader skips and a word that only a screen reader reads', async () => {
        const wrapper = mount(await wrapTestComponent('sw-experience-studio-overview-empty-value', { sync: true }));
        const [sign, word] = wrapper.findAll('span.sw-experience-studio-overview-empty-value > span');

        expect(sign.text()).toBe('sw-experience-studio.overview.emptyValue.sign');
        expect(sign.attributes('aria-hidden')).toBe('true');
        expect(word.text()).toBe('sw-experience-studio.overview.emptyValue.text');
        expect(word.classes()).toEqual(['visually-hidden']);
        expect(word.attributes('aria-hidden')).toBeUndefined();
    });
});
