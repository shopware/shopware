/**
 * @sw-package framework
 */
import './index';

describe('module/sw-nexus', () => {
    /** @characterization */
    it('should register the entry point and selection components', () => {
        expect(Shopware.Component.getComponentRegistry().has('sw-nexus-entry-point')).toBe(true);
        expect(Shopware.Component.getComponentRegistry().has('sw-nexus-selection')).toBe(true);
    });
});
