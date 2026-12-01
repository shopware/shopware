/**
 * @sw-package framework
 *
 * Builds the compare page into `compare-page/dist/`:
 *
 *     npm run build-public-api-page
 *
 * The bundle holds the generator and the break check of this checkout. The page reads stored reports from the
 * Worker in `worker/`, and compares in the browser without one, so the folder can also be opened as files.
 */
import fs from 'node:fs';
import path from 'node:path';
import { build } from 'vite';
import { ADMINISTRATION_ROOT } from '../source/checkout';
import { shortCommit } from '../source/commit-hash';
import { repositoryOf, resolveCommit } from '../source/git-source-tree';

const PAGE_ROOT = __dirname;
const OUTPUT = path.join(PAGE_ROOT, 'dist');

async function buildPage(): Promise<void> {
    await build({
        configFile: false,
        root: PAGE_ROOT,
        logLevel: 'warn',
        define: {
            // A library build keeps both, and the browser has neither.
            'process.env.NODE_ENV': JSON.stringify('production'),
            __dirname: JSON.stringify('/'),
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
            lib: {
                entry: path.join(PAGE_ROOT, 'main.ts'),
                // A page that is opened as a file cannot load a module script.
                formats: ['iife'],
                name: 'PublicApiComparePage',
                fileName: () => 'compare-page.js',
            },
        },
    });

    const generator = shortCommit(resolveCommit(repositoryOf(ADMINISTRATION_ROOT), 'HEAD'));

    fs.writeFileSync(
        path.join(OUTPUT, 'index.html'),
        fs.readFileSync(path.join(PAGE_ROOT, 'index.html'), 'utf8').replace('%GENERATOR%', generator),
    );
    fs.copyFileSync(path.join(PAGE_ROOT, 'worker/_headers'), path.join(OUTPUT, '_headers'));
}

buildPage().catch((error: unknown) => {
    process.stderr.write(`${error instanceof Error ? (error.stack ?? error.message) : String(error)}\n`);
    process.exitCode = 1;
});
