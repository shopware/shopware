/**
 * @sw-package framework
 */
import SystemCheckRegistry from './system-check-registry';

describe('module/sw-settings-system-check/service/system-check-registry', () => {
    it('should return an empty view for a check without an entry', () => {
        expect(new SystemCheckRegistry().get('MyCheck')).toEqual({});
    });

    it('should merge a later registration into the existing view', () => {
        const registry = new SystemCheckRegistry();

        registry.register('MyCheck', { resolveRoute: 'sw.settings.cache.index' });
        registry.register('MyCheck', { component: 'my-check-result' });

        expect(registry.get('MyCheck')).toEqual({ component: 'my-check-result', resolveRoute: 'sw.settings.cache.index' });
    });
});
