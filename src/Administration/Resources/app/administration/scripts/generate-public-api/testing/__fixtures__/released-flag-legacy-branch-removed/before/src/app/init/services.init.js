/**
 * @sw-package framework
 */
import createExampleLegacyService from '../service/example-legacy.service';

if (!Shopware.Feature.isActive('v6.8.0.0')) {
    // eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
    Shopware.Service().register('exampleLegacyService', () => {
        return createExampleLegacyService();
    });
}
