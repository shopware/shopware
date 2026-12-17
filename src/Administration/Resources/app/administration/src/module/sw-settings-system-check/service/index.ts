/**
 * @sw-package framework
 */
import type { SubContainer } from '../../../global.types';
import SystemCheckApiService from './system-check.api.service';
import SystemCheckRegistry from './system-check-registry';

declare global {
    interface ServiceContainer extends SubContainer<'service'> {
        systemCheckApiService: SystemCheckApiService;
        systemCheckRegistry: SystemCheckRegistry;
    }
}

/**
 * @private
 */
Shopware.Service().register('systemCheckApiService', () => {
    return new SystemCheckApiService(Shopware.Application.getContainer('init').httpClient, Shopware.Service('loginService'));
});

const registry = new SystemCheckRegistry();

/**
 * @private
 */
Shopware.Service().register('systemCheckRegistry', () => registry);

registry.register('AppUrlVerification', { component: 'sw-settings-system-check-app-url' });
registry.register('AdministrationReadiness', {
    component: 'sw-settings-system-check-administration',
    resolveRoute: 'sw.settings.cache.index',
});
['SalesChannelsReadiness', 'ProductDetailReadiness', 'ProductListingReadiness'].forEach((name) => {
    registry.register(name, {
        component: 'sw-settings-system-check-storefront-pages',
        resolveRoute: 'sw.settings.cache.index',
    });
});
registry.register('LocalesReadiness', {
    component: 'sw-settings-system-check-locales',
    resolveRoute: 'sw.settings.language.index',
});
registry.register('ShopId', { component: 'sw-settings-system-check-shop-id' });
registry.register('AppSystem', {
    component: 'sw-settings-system-check-app-system',
    resolveRoute: 'sw.extension.my-extensions.listing.app',
});
