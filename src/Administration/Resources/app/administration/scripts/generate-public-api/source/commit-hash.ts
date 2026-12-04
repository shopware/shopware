/**
 * @sw-package framework
 *
 * A commit taken from outside, from an address, a stored report or an answer of GitHub, goes into addresses and
 * storage keys unencoded. So only a full hash is taken.
 */

/** @private */
export const COMMIT_HASH_PATTERN = '[0-9a-f]{40}';

const COMMIT_HASH = new RegExp(`^${COMMIT_HASH_PATTERN}$`);

/**
 * @private
 *
 * A string that `isCommitHash` checked.
 */
export type CommitHash = string & { readonly checkedCommitHash: unique symbol };

/** @private */
export function isCommitHash(value: unknown): value is CommitHash {
    return typeof value === 'string' && COMMIT_HASH.test(value);
}

/** @private */
export function shortCommit(commit: string): string {
    return commit.slice(0, 12);
}
