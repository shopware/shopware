/**
 * @sw-package framework
 *
 * Builds the compare page into `compare-page/dist/`:
 *
 *     npm run build-public-api-page
 *
 * One classic script holds Vue, the Meteor components, the generator and the break check of this checkout, so the
 * page also opens as a file. It reads stored reports from the Worker in `worker/`, and compares in the browser
 * without one.
 */
import fs from 'node:fs';
import path from 'node:path';
import vue from '@vitejs/plugin-vue';
import { build } from 'vite';
import { ADMINISTRATION_ROOT } from '../source/checkout';
import { repositoryOf, resolveCommit } from '../source/git-source-tree';

const PAGE_ROOT = __dirname;
const OUTPUT = path.join(PAGE_ROOT, 'dist');

async function buildPage(): Promise<void> {
    await build({
        configFile: false,
        root: PAGE_ROOT,
        logLevel: 'warn',
        plugins: [vue()],
        define: {
            PUBLIC_API_CHECKER: JSON.stringify(resolveCommit(repositoryOf(ADMINISTRATION_ROOT), 'HEAD')),
            // A library build keeps both, and the browser has neither.
            'process.env.NODE_ENV': JSON.stringify('production'),
            __dirname: JSON.stringify('/'),
            __VUE_OPTIONS_API__: 'true',
            __VUE_PROD_DEVTOOLS__: 'false',
            __VUE_PROD_HYDRATION_MISMATCH_DETAILS__: 'false',
        },
        resolve: {
            alias: {
                'node:fs': path.join(PAGE_ROOT, 'browser-stubs/fs.ts'),
                'node:path': path.join(PAGE_ROOT, 'browser-stubs/path.ts'),
            },
        },
        build: {
            outDir: OUTPUT,
            emptyOutDir: true,
            cssCodeSplit: false,
            lib: {
                entry: path.join(PAGE_ROOT, 'main.ts'),
                // A page that is opened as a file cannot load a module script.
                formats: ['iife'],
                name: 'PublicApiComparePage',
                fileName: () => 'compare-page.js',
                cssFileName: 'compare-page',
            },
        },
    });

    fs.copyFileSync(path.join(PAGE_ROOT, 'index.html'), path.join(OUTPUT, 'index.html'));
    fs.copyFileSync(path.join(PAGE_ROOT, 'worker/_headers'), path.join(OUTPUT, '_headers'));
}

buildPage().catch((error: unknown) => {
    process.stderr.write(`${error instanceof Error ? (error.stack ?? error.message) : String(error)}\n`);
    process.exitCode = 1;
});
