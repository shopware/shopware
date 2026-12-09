/**
 * @sw-package framework
 *
 * End-to-end check against an Administration other than the one running the
 * tooling, standing in for an older Shopware version: it has no
 * extension-tooling/ folder, and its global.types.ts declares a global the
 * running Administration does not have.
 */

import fs from 'fs';
import path from 'path';
import { checkExtensions } from '../check';
import {
    cleanupTempProject,
    createTempProject,
    createVendorAdmin,
    realAdministrationRoot,
    writeFile,
    writePluginsConfig,
} from '../test-helpers';

const CHECK_TIMEOUT = 300000;

/**
 * Checking against another Shopware version needs the tooling and the Shopware
 * codebase decoupled, without relying on files only recent versions ship.
 * @behavior
 * @see https://github.com/shopware/shopware-cli/issues/1727#issuecomment-7549869720
 */
describe('extension tooling against another Administration (e2e)', () => {
    /** @behavior */
    it(
        'type-checks with the types of the checked Administration and the tools of the running one',
        async () => {
            const projectRoot = createTempProject('sw-tooling-other-admin-');
            const administrationRoot = createVendorAdmin(projectRoot, { entitySchema: 'real' });

            try {
                fs.rmSync(path.join(administrationRoot, 'extension-tooling'), { recursive: true });
                fs.appendFileSync(
                    path.join(administrationRoot, 'src', 'global.types.ts'),
                    '\ndeclare global {\n    interface Window {\n        swCheckedAdministrationProbe: string;\n    }\n}\n',
                );
                writeFile(path.join(projectRoot, 'custom/plugins/Plug/composer.json'), '{}\n');
                writeFile(path.join(projectRoot, 'custom/plugins/Plug/src/Resources/app/administration/src/main.ts'), [
                    'export const probe: string = window.swCheckedAdministrationProbe;',
                ]);
                writePluginsConfig(projectRoot, [
                    {
                        technicalName: 'Plug',
                        basePath: 'custom/plugins/Plug/src',
                        administrationPath: 'Resources/app/administration/src',
                    },
                ]);

                const check = await checkExtensions({
                    projectRoot,
                    administrationRoot,
                    toolingAdministrationRoot: realAdministrationRoot,
                    only: 'Plug',
                });

                expect(check.fatalDiagnostics).toEqual([]);
                expect(check.results[0].typescript.status).toBe('passed');
            } finally {
                cleanupTempProject(projectRoot);
            }
        },
        CHECK_TIMEOUT,
    );
});
