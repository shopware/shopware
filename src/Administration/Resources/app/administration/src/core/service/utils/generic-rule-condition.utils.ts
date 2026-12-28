/**
 * @sw-package framework
 *
 * @module core/service/utils/object
 *
 * @private
 */
export default {
    getPlaceholderSnippet,
};

function getPlaceholderSnippet(fieldType: string): string {
    switch (fieldType) {
        case 'datetime':
        case 'date':
        case 'time':
            return `sw-datepicker.${fieldType}.placeholder`;
        case 'timezone':
            return 'global.sw-condition-generic.timezone.placeholder';
        default:
            return '';
    }
}
