/**
 * @sw-package framework
 */
export default class ContentElementUtil {

    /**
     * Whether an event comes from a control that the listening element renders, such as the pagination of a listing.
     * The control carries the element id of the element that renders it.
     * Without the content system, the element and its controls both have no element id.
     *
     * @param {string|null|undefined} controlElementId - The element id the event carries.
     * @param {string|null|undefined} elementId - The element id of the listening element.
     * @returns {boolean}
     */
    static isOwnControl(controlElementId, elementId) {
        return (controlElementId ?? null) === (elementId ?? null);
    }
}
