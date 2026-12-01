/**
 * @sw-package framework
 */
import './index';

jest.mock('./acl', () => jest.fn());

describe('module/sw-nexus', () => {
    /** @characterization */
    it('should register the entry point component', () => {
        expect(Shopware.Component.getComponentRegistry().has('sw-nexus-entry-point')).toBe(true);
    });
});
