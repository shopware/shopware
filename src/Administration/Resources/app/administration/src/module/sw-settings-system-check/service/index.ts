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

/**
 * @private
 */
Shopware.Service().register('systemCheckRegistry', () => new SystemCheckRegistry());
