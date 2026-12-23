/**
 * @sw-package framework
 *
 * Writes the checked-in types of the global components and directives:
 *
 *     composer admin:generate-global-components
 *
 * `generate-global-components.spec.ts` fails when the file differs from what this writes.
 */
import fs from 'node:fs';
import path from 'node:path';
import { ADMINISTRATION_ROOT, currentSnapshotOptions } from '../generate-public-api/source/checkout';
import { readSourceTree } from '../generate-public-api/source/source-tree';
import { readGlobalNames } from './global-names';
import { renderDeclarations } from './render-declarations';

/** @private */
export const DECLARATIONS_FILE = path.join(ADMINISTRATION_ROOT, 'src/global-components.d.ts');

/** @private The declarations of this Administration checkout. */
export function generateDeclarations(): string {
    return renderDeclarations(readGlobalNames(readSourceTree(ADMINISTRATION_ROOT), currentSnapshotOptions()));
}

if (require.main === module) {
    fs.writeFileSync(DECLARATIONS_FILE, generateDeclarations());
}
