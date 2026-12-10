/**
 * @sw-package framework
 *
 * @experimental stableVersion:v6.8.0 feature:ADMIN_EXTENSION_TOOLING
 *
 * Writes the lookup data of the installed Administration below `var/`, which the
 * ESLint rules `no-unknown-public-api` and `no-removed-public-api` read to warn
 * about plugin uses that the installed Administration does not have and that
 * the next major removes or changes. It is rebuilt on every run, so it never
 * needs invalidating.
 */

import fs from 'fs';
import path from 'path';
import { lookupDataOf } from '../generate-public-api/lookup-data/lookup-data';
import { buildModel } from '../generate-public-api/read/build-model';
import { currentSnapshotOptions } from '../generate-public-api/source/checkout';
import { readSourceTree } from '../generate-public-api/source/source-tree';
import { relativePosix, STATE_DIR, writeStateFile } from './shared';
import type { PublicApiTarget } from './shared';
import { record, warn } from './setup-context';
import type { GeneratorContext } from './setup-context';

export const PUBLIC_API_FILE = 'public-api.json';

/** Removes the data of an earlier run, so the rule does not judge against an Administration it no longer matches. */
function removeStaleData(context: GeneratorContext, filePath: string): void {
    if (!fs.existsSync(filePath)) {
        return;
    }

    if (!context.dryRun) {
        fs.rmSync(filePath);
    }

    context.staleFiles.push(relativePosix(context.projectRoot, filePath));
}

/**
 * Returns the major the data is about, or `null` when the model of the
 * Administration could not be built. That is a warning: setup and check keep
 * working without the public API check.
 */
export function writePublicApiData(context: GeneratorContext): PublicApiTarget | null {
    const filePath = path.join(context.projectRoot, STATE_DIR, PUBLIC_API_FILE);
    let data;

    try {
        data = lookupDataOf(buildModel(readSourceTree(context.administrationRoot), currentSnapshotOptions()));
    } catch (error) {
        warn(
            context,
            `The public API data of the Administration could not be built, so \`check --target\` is not available: ${
                error instanceof Error ? error.message : String(error)
            }`,
        );
        removeStaleData(context, filePath);

        return null;
    }

    record(context, writeStateFile(filePath, JSON.stringify(data), context.dryRun));

    return { majorFlag: data.majorFlag, majorVersion: data.majorVersion };
}
