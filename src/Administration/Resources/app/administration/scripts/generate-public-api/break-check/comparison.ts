/**
 * @sw-package framework
 *
 * The break check on the source trees of two commits, judged by the major flags of the head. The command reads the
 * trees from git and the page from GitHub, and both end here.
 */
import { majorFlagsOf, parseFeatureConfig } from '../../feature-flags';
import type { SourceTree } from '../source/source-tree';
import { compareSourceTrees } from './break-check';
import type { Finding } from './finding';

/**
 * @private
 *
 * The two commits a check compared, as hashes, and the major flags it judged them by.
 */
export interface CommitComparison {
    base: string;
    head: string;
    majorFlags: string[];
    findings: Finding[];
}

/**
 * @private
 *
 * `headFeatureRegistry` is `feature.yaml` of the head. A change that adds a major flag and puts a break behind it
 * counts as announced.
 */
export function compareCommitTrees(
    { base, head }: { base: string; head: string },
    { baseTree, headTree }: { baseTree: SourceTree; headTree: SourceTree },
    headFeatureRegistry: string,
): CommitComparison {
    const majorFlags = majorFlagsOf(parseFeatureConfig(headFeatureRegistry));

    return { base, head, majorFlags, findings: compareSourceTrees(baseTree, headTree, majorFlags) };
}
