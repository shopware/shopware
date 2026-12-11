/**
 * @sw-package framework
 */
import fs from 'node:fs';
import path from 'node:path';
import { isPublicApiSourceFile } from '../../public-api-source-files';
import { byCodePoint } from '../helpers/code-point-order';

/**
 * @private
 *
 * The files of one Administration checkout that can declare public API. `files` holds paths below the
 * Administration root with forward slashes, for example `src/app/component/index.ts`.
 */
export interface SourceTree {
    files: readonly string[];
    has(file: string): boolean;
    read(file: string): string;
}

/**
 * @private
 *
 * The tree of `files`, whatever order they are listed in.
 */
export function sourceTreeOf(files: readonly string[], read: (file: string) => string): SourceTree {
    const known = new Set(files);
    const contents = new Map<string, string>();

    return {
        files: [...known].sort(byCodePoint),
        has: (file) => known.has(file),
        read(file) {
            let content = contents.get(file);

            if (content === undefined) {
                content = read(file);
                contents.set(file, content);
            }

            return content;
        },
    };
}

/**
 * @private
 *
 * The Administration sources of a bundle that ships them next to the Administration, such as the Storefront, by
 * the name its files get in the tree and the folder of its sources.
 */
export interface BundleSources {
    name: string;
    sourcePath: string;
}

/** The files below `directory` that can declare public API, by their path in the tree. */
function sourceFilesBelow(directory: string, prefix: string): Map<string, string> {
    return new Map(
        fs
            .readdirSync(directory, { recursive: true, encoding: 'utf8' })
            .map((file): [string, string] => [`${prefix}/${file.split(path.sep).join('/')}`, path.join(directory, file)])
            .filter(([file]) => isPublicApiSourceFile(file)),
    );
}

/**
 * @private
 *
 * Reads the source files below `<administrationRoot>/src`, without specs, mocks and fixtures, and those of the
 * bundles below `<name>/src`.
 */
export function readSourceTree(administrationRoot: string, bundles: readonly BundleSources[] = []): SourceTree {
    const files = new Map([
        ...sourceFilesBelow(path.join(administrationRoot, 'src'), 'src'),
        ...bundles.flatMap(({ name, sourcePath }) => [...sourceFilesBelow(sourcePath, `${name}/src`)]),
    ]);

    return sourceTreeOf([...files.keys()], (file) =>
        fs.readFileSync(files.get(file) ?? path.join(administrationRoot, file), 'utf8'),
    );
}
