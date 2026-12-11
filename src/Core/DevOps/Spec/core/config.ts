import { join, resolve } from 'node:path';
import type { CheckOptions } from './check.ts';

/** The Shopware project root, five levels above `src/Core/DevOps/Spec/core` */
export function projectDirFrom(moduleDir: string): string {
    return resolve(moduleDir, '../../../../..');
}

/** Where the specs and the tests that reference their examples live in this repository */
export function defaultOptions(projectDir: string): CheckOptions {
    return {
        projectDir,
        specDir: join(projectDir, 'specs'),
        testRoots: [
            join(projectDir, 'tests'),
            join(projectDir, 'src/Administration/Resources/app/administration/src'),
            join(projectDir, 'src/Administration/Resources/app/administration/test'),
            join(projectDir, 'src/Storefront/Resources/app/storefront/src'),
            join(projectDir, 'src/Storefront/Resources/app/storefront/test'),
        ],
    };
}
