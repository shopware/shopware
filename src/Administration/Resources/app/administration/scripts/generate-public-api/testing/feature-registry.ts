/**
 * @sw-package framework
 *
 * `feature.yaml` for the specs that read the major flags of a commit.
 */
import { stringify } from 'yaml';
import type { FeatureFlag } from '../../feature-flags';

/** @private */
export function featureRegistryYaml(flags: FeatureFlag[]): string {
    return stringify({ shopware: { feature: { flags } } });
}
