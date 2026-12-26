/**
 * @sw-package framework
 */

import fs from 'fs';
import path from 'path';
import { ToolingSetupError } from './errors';
import { TOOLING_LIST_PATH } from './layout';
import { parseToolingList, runtimeManifest, sparsePatterns } from './tooling-list';

const administrationRoot = path.resolve(__dirname, '../..');

const LIST = {
    paths: {
        imported: [
            'eslint-rules/',
            'src/a[b].ts',
        ],
        readByPath: ['package.json'],
        excluded: ['*.spec.*'],
    },
    packages: {
        imported: [
            'glob',
            '@babel/core',
            'eslint-plugin-sw-core-rules',
        ],
        notImported: [
            'ts-node',
            'eslint',
        ],
    },
};

const UPSTREAM = {
    scripts: {
        build: 'ts-node -T build.ts',
        'extension-tooling:upgrade': 'ts-node --transpileOnly ./scripts/extensionTooling/upgrade.ts',
    },
    dependencies: { 'ts-node': '10.9.2', vue: '3.5.0', lodash: '4.17.21' },
    devDependencies: {
        '@babel/core': '7.29.0',
        eslint: '9.39.3',
        'eslint-plugin-sw-core-rules': 'file:eslint-rules/core-rules',
        glob: '14.0.7',
    },
    overrides: { '@babel/core': '$@babel/core', lodash: '$lodash', colord: '2.9.4' },
};

describe('admin-tooling/lib/tooling-list', () => {
    describe('parseToolingList', () => {
        /** @characterization */
        it('reads the list and keeps keys it does not know', () => {
            const list = parseToolingList(JSON.stringify({ ...LIST, commands: ['upgrade'] }));

            expect(list.paths.imported).toEqual(LIST.paths.imported);
            expect(list.packages.notImported).toEqual(LIST.packages.notImported);
        });

        /** @characterization */
        it.each([
            [
                'no JSON',
                '{',
                'is not valid JSON',
            ],
            [
                'a missing group',
                JSON.stringify({ paths: LIST.paths }),
                '"packages.imported" is not a list of names',
            ],
            [
                'an entry that is no name',
                JSON.stringify({ ...LIST, packages: { ...LIST.packages, notImported: [''] } }),
                '"packages.notImported" is not a list of names',
            ],
            [
                'an entry with a line break',
                JSON.stringify({ ...LIST, paths: { ...LIST.paths, excluded: ['*.spec.*\n/composer.json'] } }),
                '"paths.excluded" is not a list of names',
            ],
            [
                'a path that leaves the Administration',
                JSON.stringify({ ...LIST, paths: { ...LIST.paths, readByPath: ['../../composer.json'] } }),
                '"paths.readByPath" names a path outside the Administration: ../../composer.json',
            ],
            [
                'an absolute path',
                JSON.stringify({ ...LIST, paths: { ...LIST.paths, imported: ['/etc/'] } }),
                '"paths.imported" names a path outside the Administration: /etc/',
            ],
        ])('rejects %s', (_, json, message) => {
            expect(() => parseToolingList(json)).toThrow(ToolingSetupError);
            expect(() => parseToolingList(json)).toThrow(message);
        });

        /**
         * The package only works while it can read the list of the tooling it fetches.
         * A change to the format of the list, or a listed package the Administration does not declare, fails here.
         * @characterization
         */
        it('reads the list of this Administration and finds every listed package in its package.json', () => {
            const list = parseToolingList(fs.readFileSync(path.join(administrationRoot, TOOLING_LIST_PATH), 'utf8'));
            const upstream = JSON.parse(
                fs.readFileSync(path.join(administrationRoot, 'package.json'), 'utf8'),
            ) as Parameters<typeof runtimeManifest>[1];
            const manifest = runtimeManifest(list, upstream);

            expect(Object.keys(manifest.dependencies)).toHaveLength(
                list.packages.imported.length + list.packages.notImported.length,
            );
            expect(manifest.dependencies['patch-package']).toBeDefined();
            expect(list.paths.readByPath).toEqual(
                expect.arrayContaining([
                    'package.json',
                    'package-lock.json',
                    'patches/',
                ]),
            );
        });
    });

    /** @characterization */
    it('anchors the paths in the Administration and lets the exclusions decide', () => {
        expect(sparsePatterns(LIST)).toEqual([
            '/src/Administration/Resources/app/administration/package.json',
            '/src/Administration/Resources/app/administration/eslint-rules/',
            '/src/Administration/Resources/app/administration/src/a\\[b\\].ts',
            '!*.spec.*',
        ]);
    });

    describe('runtimeManifest', () => {
        /** @characterization */
        it('keeps the upgrade script and only the listed packages, at the versions the Administration pins', () => {
            const manifest = runtimeManifest(LIST, UPSTREAM);

            expect(manifest.scripts).toEqual({
                'extension-tooling:upgrade': UPSTREAM.scripts['extension-tooling:upgrade'],
            });
            expect(manifest.dependencies).toEqual({
                '@babel/core': '7.29.0',
                eslint: '9.39.3',
                'eslint-plugin-sw-core-rules': 'file:eslint-rules/core-rules',
                glob: '14.0.7',
                'ts-node': '10.9.2',
            });
            expect(manifest.private).toBe(true);
        });

        /** @characterization */
        it('drops an override that points at a dependency it left out', () => {
            expect(runtimeManifest(LIST, UPSTREAM).overrides).toEqual({ '@babel/core': '$@babel/core', colord: '2.9.4' });
        });

        /** @characterization */
        it('names the listed packages the Administration does not depend on', () => {
            const list = { ...LIST, packages: { imported: ['glob', 'left-pad'], notImported: ['tsx'] } };

            expect(() => runtimeManifest(list, UPSTREAM)).toThrow(
                new ToolingSetupError(
                    'extension-tooling/upgrade-tooling.json names packages the Administration does not depend on: left-pad, tsx.',
                ),
            );
        });

        /** @characterization */
        it('says so when the Administration has no upgrade script', () => {
            expect(() => runtimeManifest(LIST, { ...UPSTREAM, scripts: {} })).toThrow(
                'The Administration has no npm script "extension-tooling:upgrade".',
            );
        });
    });
});
