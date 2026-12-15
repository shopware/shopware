/**
 * @sw-package framework
 */

const fs = require('fs');
const os = require('os');
const path = require('path');
const { packageOf, packagesImportedBy, relativeClosure } = require('./imports');

describe('extension-tooling-package/lib/imports', () => {
    let directory;

    beforeEach(() => {
        directory = fs.mkdtempSync(path.join(os.tmpdir(), 'sw-imports-'));
    });

    afterEach(() => {
        fs.rmSync(directory, { recursive: true, force: true });
    });

    function write(file, content) {
        fs.mkdirSync(path.dirname(path.join(directory, file)), { recursive: true });
        fs.writeFileSync(path.join(directory, file), content);

        return path.join(directory, file);
    }

    it('maps bare specifiers to packages and ignores paths, built-ins, virtual modules and the src alias', () => {
        expect(packageOf('@vue/test-utils/dist/vue-test-utils.cjs.js')).toBe('@vue/test-utils');
        expect(packageOf('lodash/get')).toBe('lodash');
        for (const specifier of [
            './a',
            '../b',
            'node:fs',
            'fs/promises',
            'shopware:utils',
            'src/core/shopware',
            '/abs',
        ]) {
            expect(packageOf(specifier)).toBeNull();
        }
    });

    it('drops type-only imports when only the runtime packages are asked for', () => {
        const file = write(
            'a.ts',
            ["import type { Plugin } from 'vite';", "import { ref } from 'vue';", "const x = require('yaml');"].join('\n'),
        );

        expect([...packagesImportedBy([file])].sort()).toEqual(['vite', 'vue', 'yaml']);
        expect([...packagesImportedBy([file], true)].sort()).toEqual(['vue', 'yaml']);
    });

    it('follows relative imports, taking every file a folder import may load', () => {
        const entry = write('entry.js', "require('./transform');\nimport x from './leaf';\n");

        write('transform/index.js', "module.exports = require('jiti')(__filename)('./index.ts');");
        write('transform/index.ts', "import MagicString from 'magic-string';\nexport default MagicString;");
        write('leaf.ts', "import './never';");

        const { files, packages } = relativeClosure([entry], (file) => file.endsWith('leaf.ts'));

        expect([...files].map((file) => path.relative(directory, file)).sort()).toEqual([
            'entry.js',
            'leaf.ts',
            'transform/index.js',
            'transform/index.ts',
        ]);
        expect([...packages].sort()).toEqual(['jiti', 'magic-string']);
    });
});
