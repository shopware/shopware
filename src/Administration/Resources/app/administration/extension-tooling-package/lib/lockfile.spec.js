/**
 * @sw-package framework
 */

const { isToolchainPackage, pruneLockfile } = require('./lockfile');

/** A lockfile in the layout npm writes, with nested copies where versions conflict. */
const LOCK = {
    name: 'administration',
    lockfileVersion: 3,
    requires: true,
    packages: {
        '': { name: 'administration', dependencies: { vue: '3.5.0' }, devDependencies: { jest: '30.0.0' } },
        'node_modules/vue': {
            version: '3.5.0',
            dependencies: { '@vue/shared': '3.5.0' },
            peerDependencies: { typescript: '*' },
        },
        'node_modules/@vue/shared': { version: '3.5.0', dev: true },
        'node_modules/typescript': { version: '5.7.3', dev: true },
        'node_modules/pinia': { version: '2.0.0', dependencies: { 'vue-demi': '^0.14' }, peerDependencies: { vue: '^3' } },
        'node_modules/vue-demi': { version: '0.13.0' },
        'node_modules/pinia/node_modules/vue-demi': { version: '0.14.0' },
        'node_modules/@vue/vue3-jest': {
            version: '29.0.0',
            dependencies: { chalk: '^4' },
            peerDependencies: { jest: '29' },
            dev: true,
        },
        'node_modules/chalk': { version: '4.1.2', dev: true },
        'node_modules/jest': { version: '30.0.0', dev: true },
        'node_modules/@swc/core': {
            version: '1.10.0',
            optionalDependencies: { '@swc/core-linux-x64-gnu': '1.10.0' },
            dev: true,
        },
        'node_modules/@swc/core-linux-x64-gnu': {
            version: '1.10.0',
            os: ['linux'],
            cpu: ['x64'],
            optional: true,
            dev: true,
        },
        'node_modules/eslint-plugin-sw-core-rules': { resolved: 'eslint-rules/core-rules', link: true },
        'node_modules/unused': { version: '1.0.0' },
    },
};

describe('extension-tooling-package/lib/lockfile', () => {
    it('keeps the closure of the roots, nested copies included, and pins the roots', () => {
        const { packageJson, lock, missing, count } = pruneLockfile(LOCK, ['pinia', 'vue'], 'bundle');

        expect(Object.keys(lock.packages).sort()).toEqual([
            '',
            'node_modules/@vue/shared',
            'node_modules/pinia',
            'node_modules/pinia/node_modules/vue-demi',
            'node_modules/typescript',
            'node_modules/vue',
        ]);
        expect(packageJson.dependencies).toEqual({ pinia: '2.0.0', vue: '3.5.0' });
        expect(lock.packages[''].dependencies).toEqual(packageJson.dependencies);
        // The root no longer tells dev from production.
        expect(lock.packages['node_modules/@vue/shared']).toEqual({ version: '3.5.0' });
        expect(missing).toEqual([]);
        expect(count).toBe(5);
    });

    it('keeps platform packages optional and leaves out linked file: packages', () => {
        const { lock, missing } = pruneLockfile(LOCK, ['@swc/core', 'eslint-plugin-sw-core-rules'], 'tools');

        expect(lock.packages['node_modules/@swc/core-linux-x64-gnu']).toMatchObject({ optional: true });
        expect(lock.packages).not.toHaveProperty(['node_modules/eslint-plugin-sw-core-rules']);
        expect(missing).toEqual(['eslint-plugin-sw-core-rules']);
    });

    it('leaves skipped packages out as roots and peers, but not as plain dependencies', () => {
        const { lock, packageJson } = pruneLockfile(LOCK, ['@vue/vue3-jest', 'jest'], 'bundle', isToolchainPackage);

        expect(packageJson.dependencies).toEqual({ '@vue/vue3-jest': '29.0.0' });
        expect(Object.keys(lock.packages).sort()).toEqual(['', 'node_modules/@vue/vue3-jest', 'node_modules/chalk']);
    });

    it('carries the overrides over, with $references resolved to the declared versions', () => {
        const { packageJson } = pruneLockfile(LOCK, ['vue'], 'tools', undefined, {
            devDependencies: { jest: '30.0.0' },
            overrides: { 'test-exclude': '7.0.1', '@vue/vue3-jest': { jest: '$jest' } },
        });

        expect(packageJson.overrides).toEqual({ 'test-exclude': '7.0.1', '@vue/vue3-jest': { jest: '30.0.0' } });
    });

    it('rejects lockfiles older than npm 7', () => {
        expect(() => pruneLockfile({ lockfileVersion: 1, packages: {} }, [], 'x')).toThrow('Unsupported lockfile version 1');
    });
});
