/**
 * @sw-package framework
 */
import { parseFeatureConfig } from '../../../feature-flags';
import { flagOptionsOf } from '../../model/flag-states';
import { featureRegistryOf } from './fixture-github';

describe('featureRegistryOf', () => {
    /** @characterization */
    it('gives the break check the flags of the case back', () => {
        const options = {
            majorFlags: ['v6.9.0.0', 'EXAMPLE_REWORK'],
            releasedFlags: ['v6.8.0.0', 'CACHE_REWORK'],
        };

        expect(flagOptionsOf(parseFeatureConfig(featureRegistryOf(options)))).toEqual(options);
    });

    /** @characterization */
    it('refuses a released flag without a released version flag it can belong to', () => {
        expect(() => featureRegistryOf({ majorFlags: ['v6.8.0.0'], releasedFlags: ['CACHE_REWORK'] })).toThrow(
            'The released flags CACHE_REWORK need a released version flag to belong to.',
        );
    });
});
