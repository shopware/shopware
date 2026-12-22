/**
 * @sw-package framework
 *
 * Removes what a major deprecated, once per major and under review:
 *
 *     npm run codemod:sweep-major -- <major, like v6.8.0> [paths below the Administration, default src]
 *
 * It changes the files in place and prints what it left for a person. See
 * technical-docs/05-global-object/02-feature-flags-deprecations.md for the steps around it.
 */
import path from 'node:path';
import { formatSummary, sweepMajor } from './sweep-major';

const [version = '', ...paths] = process.argv.slice(2);

sweepMajor({ root: path.resolve(__dirname, '../../..'), version, paths: paths.length > 0 ? paths : ['src'] })
    .then((result) => {
        process.stdout.write(formatSummary(version, result));
        // A file that does not parse was not swept, an unfinished one not to the end.
        process.exitCode = result.left.some(({ fatal }) => fatal) || result.unfinished.length > 0 ? 1 : 0;
    })
    .catch((error: unknown) => {
        process.stderr.write(`${error instanceof Error ? error.message : String(error)}\n`);
        process.exitCode = 2;
    });
