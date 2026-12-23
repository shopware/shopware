/**
 * @sw-package framework
 *
 * The list of CommonJS-only dependencies is checked in, so the `vite-8` codemod can judge a dependency of the
 * Administration that is not installed. That only holds while the list matches the installed packages.
 */

import fs from 'fs';
import path from 'path';
import { LIST_FILE, REGENERATE_COMMAND, renderList } from './generate-commonjs-dependencies';

describe('scripts/extensionTooling/generate-commonjs-dependencies', () => {
    /** @characterization */
    it('has a checked-in list that matches the installed dependencies', () => {
        expect(
            fs.readFileSync(LIST_FILE, 'utf8'),
            `${path.basename(LIST_FILE)} is stale. Run \`${REGENERATE_COMMAND}\`.`,
        ).toBe(renderList());
    });

    /** @characterization */
    it('lists a dependency without an ESM build and leaves out one that has it', () => {
        const { commonJsOnly } = JSON.parse(renderList()) as { commonJsOnly: string[] };

        expect(commonJsOnly).toContain('lodash');
        expect(commonJsOnly).not.toContain('vue');
        expect(commonJsOnly.filter((name) => name.startsWith('@types/'))).toEqual([]);
    });
});
