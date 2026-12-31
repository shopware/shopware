/**
 * @sw-package framework
 */
import './index';
import SystemCheckApiService from './system-check.api.service';
import SystemCheckRegistry from './system-check-registry';

describe('module/sw-settings-system-check/service', () => {
    it('should register the API service and the check registry', () => {
        expect(Shopware.Service('systemCheckApiService')).toBeInstanceOf(SystemCheckApiService);
        expect(Shopware.Service('systemCheckRegistry')).toBeInstanceOf(SystemCheckRegistry);
    });
});
