/**
 * @sw-package framework
 *
 * Runs the break check on two commits of a repository.
 */
import { FEATURE_REGISTRY_IN_REPOSITORY } from '../../feature-flags';
import {
    readOptionalRepositoryFileAt,
    readRepositoryFileAt,
    readSourceTreeAt,
    resolveCommit,
} from '../source/git-source-tree';
import type { GitRepository } from '../source/git-source-tree';
import { ACCEPTED_BREAKS_FILE, acceptBreaks, parseAcceptedBreaks } from './accepted-breaks';
import { compareCommitTrees } from './comparison';
import type { CommitComparison } from './comparison';

/**
 * @private
 *
 * Both commits are read with the generator of this checkout and the major flags of the head. The check prints no
 * snapshot, so a template that no component uses does not stop it. The entries that the change adds to the
 * accepted breaks accept their breaks.
 */
export function compareCommits(repository: GitRepository, base: string, head: string): CommitComparison {
    const commits = {
        base: resolveCommit(repository, base),
        head: resolveCommit(repository, head),
    };

    const acceptedAt = (commit: string) => {
        const content = readOptionalRepositoryFileAt(
            repository,
            commit,
            `${repository.administration}/${ACCEPTED_BREAKS_FILE}`,
        );

        return content === null ? [] : parseAcceptedBreaks(content);
    };
    const comparison = compareCommitTrees(
        commits,
        {
            baseTree: readSourceTreeAt(repository, commits.base),
            headTree: readSourceTreeAt(repository, commits.head),
        },
        readRepositoryFileAt(repository, commits.head, FEATURE_REGISTRY_IN_REPOSITORY),
    );

    return acceptBreaks(comparison, acceptedAt(commits.base), acceptedAt(commits.head));
}
