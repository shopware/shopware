/**
 * @sw-package framework
 *
 * The break check on the source trees of two commits, judged by the major and the released flags of the head. The
 * command reads the trees from git and the page from GitHub, and both end here.
 */
import { parseFeatureConfig } from '../../feature-flags';
import { snapshotOptionsOf } from '../read/build-model';
import type { SourceTree } from '../source/source-tree';
import { explainSourceTrees } from './break-check';
import type { ExplainedFinding, FindingGroup } from './finding';
import { changedCode } from './finding-code';
import type { CodeBlock } from './finding-code';

/**
 * @private
 *
 * A finding with what the page shows about it in full: the detail of the break check, and the code that changed,
 * cut out of both commits.
 */
export type DetailedFinding = ExplainedFinding & { code?: { changed?: CodeBlock } };

/**
 * @private
 *
 * The two commits a check compared, as hashes, and the major flags it judged them by.
 */
export interface CommitComparison {
    base: string;
    head: string;
    majorFlags: readonly string[];
    findings: DetailedFinding[];
}

/** The groups whose findings the page shows one at a time. The others keep their summary, so a report stays small. */
const WITH_DETAIL: readonly FindingGroup[] = [
    'Break',
    'Allowed',
];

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
    const options = snapshotOptionsOf(parseFeatureConfig(headFeatureRegistry));
    const findings = explainSourceTrees(baseTree, headTree, options).map(
        (finding): DetailedFinding =>
            WITH_DETAIL.includes(finding.group)
                ? {
                      ...finding,
                      code: { changed: changedCode(finding, baseTree, headTree) },
                  }
                : { ...finding, detail: {} },
    );

    return { base, head, majorFlags: options.majorFlags, findings };
}
