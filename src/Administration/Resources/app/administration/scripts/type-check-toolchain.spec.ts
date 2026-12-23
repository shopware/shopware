/**
 * @sw-package framework
 *
 * The Administration has two TypeScript versions, see `technical-docs/11-code-quality/05-type-check.md`.
 * These tests keep a script from running on the wrong one.
 */
import fs from 'node:fs';
import path from 'node:path';

interface PackageJson {
    version: string;
    scripts: Record<string, string>;
    devDependencies: Record<string, string>;
}

const ADMINISTRATION_ROOT = path.resolve(__dirname, '..');
const EXACT_VERSION = /^\d+\.\d+\.\d+(?:-[\w.]+)?$/;

function readPackage(directory: string): PackageJson {
    return JSON.parse(fs.readFileSync(path.join(ADMINISTRATION_ROOT, directory, 'package.json'), 'utf8')) as PackageJson;
}

describe('type check toolchain', () => {
    /** @characterization */
    it('keeps TypeScript 5 at the root for ESLint, Jest and ts-node', () => {
        expect(readPackage('.').devDependencies.typescript).toMatch(/^5\./);
        expect(readPackage('node_modules/typescript').version).toMatch(/^5\./);
    });

    /** @characterization */
    it('pins TypeScript 7 and the content mapper to exact versions', () => {
        const { devDependencies } = readPackage('build/typescript-7');

        expect(devDependencies.typescript).toMatch(/^7\./);
        expect(devDependencies.typescript).toMatch(EXACT_VERSION);
        expect(devDependencies['@vue/content-mapper']).toMatch(EXACT_VERSION);
    });

    /**
     * `tsc` in a script is `node_modules/.bin/tsc`, which is TypeScript 5.
     * @characterization
     */
    it('names the compiler of the type check by its path', () => {
        const { scripts } = readPackage('.');
        const bareCompiler = Object.entries(scripts)
            .filter(([, command]) => /(?:^|[\s;&|])(?:npx\s+)?(?:vue-)?tsc(?=$|[\s;&|])/.test(command))
            .map(([name]) => name);

        expect(scripts['lint:types']).toContain('build/typescript-7/node_modules/typescript/bin/tsc');
        expect(bareCompiler).toEqual([]);
    });
});
