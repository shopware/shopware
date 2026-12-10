/**
 * @sw-package framework
 *
 * The Administration checkout this script runs in: where it is, and which of its feature flags are major and released
 * flags.
 */
import path from 'node:path';
import { loadFeatureConfig } from '../../feature-flags';
import { snapshotOptionsOf } from '../read/build-model';
import type { SnapshotOptions } from '../read/build-model';

/** @private */
export const ADMINISTRATION_ROOT = path.resolve(__dirname, '../../..');

/** @private */
export function currentSnapshotOptions(): SnapshotOptions {
    return snapshotOptionsOf(loadFeatureConfig());
}
