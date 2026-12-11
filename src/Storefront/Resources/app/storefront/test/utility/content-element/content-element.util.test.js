import ContentElementUtil from 'src/utility/content-element/content-element.util';

/**
 * @sw-package framework
 */
describe('ContentElementUtil', () => {
    test.each([
        ['accepts the control of the element', 'listing', 'listing', true],
        ['ignores the control of another element', 'other-listing', 'listing', false],
        ['ignores a control without element id when the element has one', null, 'listing', false],
        ['ignores a control with element id when the element has none', 'listing', null, false],
        ['accepts a control without the content system', null, null, true],
        ['treats a missing element id like none', undefined, null, true],
    ])('%s', (_case, controlElementId, elementId, expected) => {
        expect(ContentElementUtil.isOwnControl(controlElementId, elementId)).toBe(expected);
    });
});
