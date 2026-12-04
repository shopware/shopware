/**
 * @sw-package framework
 *
 * The repository the page compares commits of, where the Administration is in it, and the addresses of its files.
 */
import type { CodeBlock } from '../break-check/finding-code';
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

/**
 * @private
 *
 * The page of the first change of a block in the diff of two commits on GitHub, as the break check compares them:
 * the base commit with the head commit, not with the commit they share. GitHub names a file of the diff by the
 * SHA-256 of its path, and a line by the commit that has it, `L` for the base commit and `R` for the head commit.
 */
export async function changeUrl(commits: { base: string; head: string }, block: CodeBlock): Promise<string | undefined> {
    const change = block.lines.find(({ type }) => type === '-' || type === '+');
    const [side, line] = change?.type === '-' ? ['L', change.before] : ['R', change?.after];

    if (line === undefined) {
        return undefined;
    }

    const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(`${ADMINISTRATION}/${block.file}`));
    const hash = Array.from(new Uint8Array(digest), (byte) => byte.toString(16).padStart(2, '0')).join('');

    return `https://github.com/${REPOSITORY}/compare/${commits.base}..${commits.head}#diff-${hash}${side}${line}`;
}
