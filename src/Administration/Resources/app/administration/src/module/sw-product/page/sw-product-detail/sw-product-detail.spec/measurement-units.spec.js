/**
 * @sw-package inventory
 */

import { registerCmsPageStoreStub, setupProductDetailPage, silenceBaselinedPageDeprecations } from './setup';

describe('module/sw-product/page/sw-product-detail', () => {
    let wrapper;

    let restoreConsoleError;

    beforeAll(() => {
        restoreConsoleError = silenceBaselinedPageDeprecations();
        registerCmsPageStoreStub();
    });

    beforeEach(async () => {
        wrapper = await setupProductDetailPage();
    });

    afterEach(() => {
        if (wrapper) {
            wrapper.unmount();
        }
    });

    afterAll(() => {
        restoreConsoleError();
    });

    it('should initialize with default units when no preferences exist', async () => {
        await wrapper.vm.initProductMeasurementUnits();

        expect(wrapper.vm.previousLengthUnit).toBe('mm');
        expect(wrapper.vm.previousWeightUnit).toBe('kg');
        expect(Shopware.Store.get('swProductDetail').setLengthUnit).toHaveBeenCalledWith('mm');
        expect(Shopware.Store.get('swProductDetail').setWeightUnit).toHaveBeenCalledWith('kg');
    });

    it('should initialize with preferred units when they exist', async () => {
        const preferredUnits = {
            length: 'cm',
            weight: 'g',
        };

        Shopware.Service('userConfigService').search.mockResolvedValue({
            data: {
                'measurement.preferenceUnits': preferredUnits,
            },
        });

        await wrapper.vm.initProductMeasurementUnits();

        expect(wrapper.vm.previousLengthUnit).toBe('cm');
        expect(wrapper.vm.previousWeightUnit).toBe('g');
        expect(Shopware.Store.get('swProductDetail').setLengthUnit).toHaveBeenCalledWith('cm');
        expect(Shopware.Store.get('swProductDetail').setWeightUnit).toHaveBeenCalledWith('g');
    });

    it('should initialize with default units when the preferences cannot be loaded', async () => {
        Shopware.Service('userConfigService').search.mockRejectedValue(new Error('Request failed'));

        await wrapper.vm.initProductMeasurementUnits();

        expect(wrapper.vm.previousLengthUnit).toBe('mm');
        expect(wrapper.vm.previousWeightUnit).toBe('kg');
        expect(Shopware.Store.get('swProductDetail').setLengthUnit).toHaveBeenCalledWith('mm');
        expect(Shopware.Store.get('swProductDetail').setWeightUnit).toHaveBeenCalledWith('kg');
    });

    it('should save preferences only when units have changed', async () => {
        await wrapper.setData({
            previousLengthUnit: 'cm',
            previousWeightUnit: 'kg',
        });

        await wrapper.vm.saveProduct();

        expect(Shopware.Service('userConfigService').upsert).toHaveBeenCalled();
        expect(wrapper.vm.previousLengthUnit).toBe('mm');
        expect(wrapper.vm.previousWeightUnit).toBe('kg');
    });

    it('should not save preferences when units have not changed', async () => {
        await wrapper.setData({
            previousLengthUnit: 'mm',
            previousWeightUnit: 'kg',
        });

        await wrapper.vm.saveProduct();

        expect(Shopware.Service('userConfigService').upsert).not.toHaveBeenCalled();
        expect(wrapper.vm.previousLengthUnit).toBe('mm');
        expect(wrapper.vm.previousWeightUnit).toBe('kg');
    });

    it('should handle errors when saving preferences', async () => {
        await wrapper.setData({
            previousLengthUnit: 'cm',
            previousWeightUnit: 'kg',
        });

        Shopware.Service('userConfigService').upsert.mockRejectedValue(new Error('Save failed'));

        await wrapper.vm.saveProduct();

        expect(Shopware.Service('userConfigService').upsert).toHaveBeenCalled();
        // Previous units should not be updated on error
        expect(wrapper.vm.previousLengthUnit).toBe('cm');
        expect(wrapper.vm.previousWeightUnit).toBe('kg');
    });
});
