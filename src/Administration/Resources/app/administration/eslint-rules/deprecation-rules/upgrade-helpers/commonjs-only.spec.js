/**
 * @sw-package framework
 */

const fs = require('fs');
const os = require('os');
const path = require('path');
const { commonJsOnlyDependencies } = require('./commonjs-only');

describe('upgrade-helpers/commonjs-only', () => {
    let root;

    const install = (name, manifest) => {
        fs.mkdirSync(path.join(root, 'node_modules', name), { recursive: true });
        fs.writeFileSync(path.join(root, 'node_modules', name, 'package.json'), JSON.stringify({ name, ...manifest }));
    };

    beforeEach(() => {
        root = fs.mkdtempSync(path.join(os.tmpdir(), 'commonjs-only-'));
        fs.writeFileSync(
            path.join(root, 'package.json'),
            JSON.stringify({
                dependencies: { 'esm-lib': '1.0.0', '@acme/cjs': '1.0.0' },
                devDependencies: { 'cjs-lib': '1.0.0', '@types/cjs-lib': '1.0.0' },
            }),
        );
        install('esm-lib', { type: 'module', main: 'index.js' });
        install('@acme/cjs', { main: 'dist/index.js' });
        install('cjs-lib', { main: 'index.js' });
        install('transitive-cjs', { main: 'index.js' });
    });

    afterEach(() => {
        fs.rmSync(root, { recursive: true, force: true });
    });

    /** @characterization */
    it('lists the declared dependencies that ship only CommonJS, sorted', () => {
        expect(commonJsOnlyDependencies(root)).toEqual(['@acme/cjs', 'cjs-lib']);
    });

    /** @characterization */
    it('refuses to judge a declared dependency that is not installed', () => {
        fs.rmSync(path.join(root, 'node_modules', 'cjs-lib'), { recursive: true });

        expect(() => commonJsOnlyDependencies(root)).toThrow('The Administration declares cjs-lib, but it is not installed.');
    });
});
