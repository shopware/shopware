/**
 * @sw-package framework
 */

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default function createExampleLegacyService() {
    return {
        exportAll,
    };

    function exportAll() {
        return fetch('/export').then((response) => response.blob());
    }
}
