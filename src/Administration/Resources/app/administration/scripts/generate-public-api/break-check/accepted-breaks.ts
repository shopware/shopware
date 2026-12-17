/**
 * @sw-package framework
 *
 * Breaks that a team decided to make on purpose. Each entry of `public-api-accepted-breaks.json` names the rule
 * and the element of one break and says why it is accepted. The file has a code owner, so an entry needs their
 * review. Only entries that the change adds accept a break, so an old entry never accepts a later one.
 */
import type { CommitComparison, DetailedFinding } from './comparison';
import type { Finding } from './finding';

/**
 * @private
 *
 * The path of the file below the Administration folder. It sits beside `public-api/`, because the generator
 * removes every file there that it does not print.
 */
export const ACCEPTED_BREAKS_FILE = 'public-api-accepted-breaks.json';

/** @private */
export interface AcceptedBreak {
    rule: string;
    element: string;
    reason: string;
}

const KEYS = [
    'rule',
    'element',
    'reason',
] as const;

function isAcceptedBreak(value: unknown): value is AcceptedBreak {
    if (typeof value !== 'object' || value === null || Array.isArray(value)) {
        return false;
    }

    const entry = value as Record<string, unknown>;

    return (
        Object.keys(entry).every((key) => (KEYS as readonly string[]).includes(key)) &&
        KEYS.every((key) => typeof entry[key] === 'string' && entry[key].trim() !== '')
    );
}

/**
 * @private
 *
 * The entries of the file, or none when the commit has no such file.
 */
export function parseAcceptedBreaks(content: string | null): AcceptedBreak[] {
    if (content === null) {
        return [];
    }

    const entries: unknown = JSON.parse(content);

    if (!Array.isArray(entries) || !entries.every(isAcceptedBreak)) {
        throw new Error(`${ACCEPTED_BREAKS_FILE} has to be a list of entries with "rule", "element" and "reason".`);
    }

    return entries;
}

function isSameBreak(entry: AcceptedBreak, { rule, element }: Pick<Finding, 'rule' | 'element'>): boolean {
    return entry.rule === rule && entry.element === element;
}

/**
 * @private
 *
 * The entries of `head` that `base` does not have yet.
 */
export function addedEntries(base: AcceptedBreak[], head: AcceptedBreak[]): AcceptedBreak[] {
    return head.filter((entry) => !base.some((known) => isSameBreak(known, entry)));
}

/**
 * @private
 *
 * Moves each break that `accepted` names to `Allowed`, with the reason of its entry instead of a fix. An entry
 * that names no break of the change fails the check, so the file only lists breaks that happened.
 */
export function acceptBreaks(comparison: CommitComparison, accepted: AcceptedBreak[]): CommitComparison {
    const breaks = comparison.findings.filter(({ group }) => group === 'Break');
    const unused = accepted.filter((entry) => !breaks.some((finding) => isSameBreak(entry, finding)));

    if (unused.length > 0) {
        throw new Error(
            `${ACCEPTED_BREAKS_FILE} accepts ${unused.map(({ rule, element }) => `${rule} ${element}`).join(', ')}, ` +
                'which the change does not break. Remove the entries that no break needs.',
        );
    }

    return {
        ...comparison,
        findings: comparison.findings.map((finding): DetailedFinding => {
            const entry =
                finding.group === 'Break' ? accepted.find((candidate) => isSameBreak(candidate, finding)) : undefined;

            return entry === undefined ? finding : { ...finding, group: 'Allowed', fix: undefined, accepted: entry.reason };
        }),
    };
}
