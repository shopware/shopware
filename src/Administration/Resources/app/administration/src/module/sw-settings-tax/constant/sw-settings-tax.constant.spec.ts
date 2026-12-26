/**
 * @sw-package checkout
 */
import { SHIPPED_TAX_NAMES } from './sw-settings-tax.constant';

describe('module/sw-settings-tax/constant/sw-settings-tax.constant', () => {
    it('lists the names of the tax groups Shopware ships', () => {
        expect(SHIPPED_TAX_NAMES).toEqual([
            'Standard rate',
            'Reduced rate',
            'Reduced rate 2',
        ]);
    });
});
