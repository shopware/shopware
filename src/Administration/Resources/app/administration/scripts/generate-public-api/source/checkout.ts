/**
 * @sw-package framework
 *
 * The Administration checkout this script runs in: where it is, and which of its feature flags are major and released
 * flags.
 */
import path from 'node:path';
import { loadFeatureConfig } from '../../feature-flags';
import { flagOptionsOf } from '../model/flag-states';
import type { FlagOptions } from '../model/flag-states';

/** @private */
export const ADMINISTRATION_ROOT = path.resolve(__dirname, '../../..');

/** @private */
export function currentSnapshotOptions(): FlagOptions {
    return flagOptionsOf(loadFeatureConfig());
}
