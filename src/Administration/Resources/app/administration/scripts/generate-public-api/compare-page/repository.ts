/**
 * @sw-package framework
 *
 * The repository the page compares commits of, where the Administration is in it, and the addresses of its files.
 */
import type { SourceLine } from '../model/source-line';

/** @private */
export const REPOSITORY = 'shopware/shopware';

/** @private */
export const ADMINISTRATION = 'src/Administration/Resources/app/administration';

/**
 * @private
 *
 * A path in an address, each segment on its own, so a `#` or a `?` in a name stays part of the path.
 */
export function encodePath(path: string): string {
    return path.split('/').map(encodeURIComponent).join('/');
}

/**
 * @private
 *
 * The page of a line of a file below the Administration folder.
 */
export function sourceUrl(commit: string, { file, line }: SourceLine): string {
    return `https://github.com/${REPOSITORY}/blob/${commit}/${encodePath(`${ADMINISTRATION}/${file}`)}#L${line}`;
}
