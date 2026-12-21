/**
 * @sw-package framework
 *
 * Breaks that a team decided to make on purpose. Each entry of `public-api-accepted-breaks.json` names the rule
 * and the element of one break and says why it is accepted. The file has a code owner, so an entry needs their
 * review. Only entries that the change adds accept a break, so an old entry never accepts a later one. An entry
 * with a new reason counts as added, so an element can be broken on purpose again.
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

function isFilledText(value: unknown): boolean {
    return typeof value === 'string' && value.trim() !== '';
}

function isAcceptedBreak(value: unknown): value is AcceptedBreak {
    if (typeof value !== 'object' || value === null) {
        return false;
    }

    const entry = value as Record<string, unknown>;

    return Object.keys(entry).length === KEYS.length && KEYS.every((key) => isFilledText(entry[key]));
}

/** @private */
export function parseAcceptedBreaks(content: string): AcceptedBreak[] {
    const entries: unknown = JSON.parse(content);

    if (!Array.isArray(entries) || !entries.every(isAcceptedBreak)) {
        throw new Error(`${ACCEPTED_BREAKS_FILE} has to be a list of entries with "rule", "element" and "reason".`);
    }

    return entries;
}

function keyOf({ rule, element }: Pick<Finding, 'rule' | 'element'>): string {
    return `${rule} ${element}`;
}

function entryOf(entry: AcceptedBreak): string {
    return `${keyOf(entry)} ${entry.reason}`;
}

function addedReasons(base: AcceptedBreak[], head: AcceptedBreak[]): Map<string, string> {
    const known = new Set(base.map(entryOf));

    return new Map(head.filter((entry) => !known.has(entryOf(entry))).map((entry) => [keyOf(entry), entry.reason]));
}

/**
 * @private
 *
 * Moves each break that an entry added from `base` to `head` names to `Allowed`, with the reason of its entry
 * instead of a fix. An added entry that names no break of the change fails the check, so the file only lists
 * breaks that happened.
 */
export function acceptBreaks(comparison: CommitComparison, base: AcceptedBreak[], head: AcceptedBreak[]): CommitComparison {
    const reasons = addedReasons(base, head);
    const breaks = new Set(comparison.findings.filter(({ group }) => group === 'Break').map(keyOf));
    const unused = [...reasons.keys()].filter((key) => !breaks.has(key));

    if (unused.length > 0) {
        throw new Error(
            `${ACCEPTED_BREAKS_FILE} accepts ${unused.join(', ')}, which the change does not break. ` +
                'Remove the entries that no break needs.',
        );
    }

    return {
        ...comparison,
        findings: comparison.findings.map((finding): DetailedFinding => {
            const reason = finding.group === 'Break' ? reasons.get(keyOf(finding)) : undefined;

            return reason === undefined ? finding : { ...finding, group: 'Allowed', fix: undefined, accepted: reason };
        }),
    };
}
