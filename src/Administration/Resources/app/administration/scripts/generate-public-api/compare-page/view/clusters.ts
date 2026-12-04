/**
 * @sw-package framework
 *
 * Clusters the findings of a report by the component, service or store they are about. Inside a cluster, breaks
 * that share a rule and a fix become one line with their places, and additions and infos become one line of names.
 */
import { groupBy, membersOf, plural, unitOf } from './findings';
import type { Finding, FindingGroup, Part, Unit } from './findings';

/**
 * @private
 *
 * One or more findings that need the same fix: a break, or a change that a marker announced.
 */
export interface FixLine {
    type: 'fix';
    key: string;
    group: FindingGroup;
    rule: string;
    /** What the places have in common, for example `5 blocks › scope itemIndex`. */
    title: string;
    /** What changed in plain words, `null` when the break check has no words that hold for all places. */
    headline: string | null;
    /** `name` tells a place from the others of the line. A line with one place needs none beside its title. */
    places: Array<{ finding: Finding; name: string | null }>;
}

/**
 * @private
 *
 * Findings that say the same about each element, so their names are enough.
 */
export interface NamesLine {
    type: 'names';
    key: string;
    group: FindingGroup;
    /** What happened to the elements, for example `deprecated`. Additions need none beside their badge. */
    label: string | null;
    size: number;
    /** The elements by their kind, for example `data` with `limit` and `page`. */
    kinds: Array<{ kind: string; findings: Finding[] }>;
}

/** @private */
export type ClusterLine = FixLine | NamesLine;

/** @private */
export interface Cluster {
    unit: Unit;
    /** The folders of the sources below `src`, without the folder of the unit itself: `module`, `sw-order`, `component`. */
    folder: string[];
    breaks: number;
    /** The sizes of the groups, in the order of the lines. */
    counts: Array<{ group: FindingGroup; size: number }>;
    lines: ClusterLine[];
}

const FIX_GROUPS: readonly FindingGroup[] = [
    'Break',
    'Allowed',
];

const NAME_GROUPS: readonly FindingGroup[] = [
    'Addition',
    'Info',
];

const INFO_LABELS: Record<string, string> = {
    deprecation_added: 'deprecated',
};

function folderOf(findings: readonly Finding[], unit: Unit): string[] {
    const at = findings.find((finding) => finding.at !== undefined)?.at;

    if (at === undefined) {
        return [];
    }

    const folders = at.split('/').slice(1, -1);

    return folders.at(-1) === unit.name ? folders.slice(0, -1) : folders;
}

/** The fix without the names of the finding's own elements, so two places of one change compare equal. */
function fixKeyOf(finding: Finding): string {
    const own = [
        ...membersOf(finding).map(({ name }) => name),
        finding.possibleRename ?? '',
    ].filter((name) => name !== '');

    return own.reduce((fix, name) => fix.split(name).join('…'), `${finding.group}|${finding.rule}|${finding.fix ?? ''}`);
}

/**
 * @private
 *
 * The name of an element as the lines show it. A crossing is named `<element>@<block it opens in>><block it
 * closes in>`, which reads better in words.
 */
export function partName({ kind, name }: Part): string {
    const [
        ,
        element,
        from,
        to,
    ] = /^(.+)@(.+)>(.+)$/.exec(kind === 'crossing' ? name : '') ?? [];

    return element === undefined ? name : `${element} from ${from} to ${to}`;
}

function partText(part: Part): string {
    return part.kind === 'crossing' ? partName(part) : `${part.kind} ${partName(part)}`;
}

const MANY: Record<string, string> = {
    computed: 'computed properties',
    data: 'data properties',
    inject: 'injections',
};

function manyOf(kind: string): string {
    if (kind in MANY) {
        return MANY[kind];
    }

    if (kind.endsWith('y')) {
        return `${kind.slice(0, -1)}ies`;
    }

    return kind.endsWith('s') ? `${kind}es` : `${kind}s`;
}

/** Whether every place has the same part at `index`. */
function isShared(places: readonly Part[][], index: number): boolean {
    return places.every((parts) => parts[index]?.name === places[0][index]?.name);
}

/** A part all places share stays, and a part that differs becomes its number: `5 blocks`. */
function sharedParts(places: readonly Part[][]): string[] {
    return places[0].map((part, index) =>
        isShared(places, index) ? partText(part) : plural(places.length, part.kind, manyOf(part.kind)),
    );
}

/** `5 blocks › scope itemIndex` */
function titleOf(places: readonly Part[][], unit: Unit): string {
    return places[0].length === 0 ? `the whole ${unit.kind}` : sharedParts(places).join(' › ');
}

/**
 * The headline of the break check is about the element itself, the last part. When all places share that part,
 * it holds for all of them and only needs where they are: `In 5 blocks, the template variable …`. When each
 * place has an element of its own, the first one stands for the others.
 */
function headlineOf(findings: readonly Finding[], places: readonly Part[][]): string | null {
    const { headline } = findings[0].detail;

    if (headline === undefined) {
        return null;
    }

    if (!isShared(places, places[0].length - 1)) {
        return `${headline}, and ${findings.length === 2 ? '1 other' : `${findings.length - 1} others`}`;
    }

    const around = sharedParts(places).slice(0, -1);

    return around.length === 0
        ? headline
        : `In ${around.join(' › ')}, ${headline.charAt(0).toLowerCase()}${headline.slice(1)}`;
}

/** The parts that tell this place from the others, for example `block sw_card_header`. */
function placeName(parts: readonly Part[], places: readonly Part[][]): string | null {
    const own = parts.filter((_part, index) => !isShared(places, index));

    return own.length === 0 ? null : own.map(partText).join(' › ');
}

/**
 * The key of a line goes into the address of the page, so it is short: the group and the rule, and a number for
 * the second and further lines of the same rule.
 */
function withShortKeys(lines: readonly FixLine[]): FixLine[] {
    const counts = new Map<string, number>();

    return lines.map((line) => {
        const key = `${line.group}|${line.rule}`;
        const count = (counts.get(key) ?? 0) + 1;

        counts.set(key, count);

        return { ...line, key: count === 1 ? key : `${key}|${count}` };
    });
}

function fixLines(findings: readonly Finding[], unit: Unit): FixLine[] {
    return withShortKeys(fixLinesOf(findings, unit));
}

function fixLinesOf(findings: readonly Finding[], unit: Unit): FixLine[] {
    return [...groupBy(findings, fixKeyOf)]
        .map(([key, places]): FixLine => {
            const parts = places.map(membersOf);

            return {
                type: 'fix',
                key,
                group: places[0].group,
                rule: places[0].rule,
                title: titleOf(parts, unit),
                headline: headlineOf(places, parts),
                places: places.map((finding, index) => ({ finding, name: placeName(parts[index], parts) })),
            };
        })
        .sort((one, other) => other.places.length - one.places.length);
}

function byKind(findings: readonly Finding[]): NamesLine['kinds'] {
    return [...groupBy(findings, (finding) => membersOf(finding).at(-1)?.kind ?? '')].map(([kind, members]) => ({
        kind,
        findings: members,
    }));
}

function namesLines(findings: readonly Finding[], group: FindingGroup): NamesLine[] {
    if (group === 'Addition') {
        return [{ type: 'names', key: group, group, label: null, size: findings.length, kinds: byKind(findings) }];
    }

    return [...groupBy(findings, ({ rule }) => rule)].map(([rule, members]) => ({
        type: 'names',
        key: `${group}|${rule}`,
        group,
        label: INFO_LABELS[rule] ?? rule.split('_').join(' '),
        size: members.length,
        kinds: byKind(members),
    }));
}

function clusterOf(findings: readonly Finding[]): Cluster {
    const unit = unitOf(findings[0]);
    const byGroup = groupBy(findings, ({ group }) => group);
    const present = [
        ...FIX_GROUPS,
        ...NAME_GROUPS,
    ].filter((group) => byGroup.has(group));

    return {
        unit,
        folder: folderOf(findings, unit),
        breaks: byGroup.get('Break')?.length ?? 0,
        counts: present.map((group) => ({ group, size: byGroup.get(group)?.length ?? 0 })),
        lines: present.flatMap((group): ClusterLine[] => {
            const members = byGroup.get(group) ?? [];

            return FIX_GROUPS.includes(group) ? fixLines(members, unit) : namesLines(members, group);
        }),
    };
}

function mostBreaksFirst<Item extends { breaks: number }>(name: (item: Item) => string): (one: Item, other: Item) => number {
    return (one, other) => other.breaks - one.breaks || name(one).localeCompare(name(other));
}

/**
 * @private
 *
 * The clusters of `findings`, the ones with the most breaks first.
 */
export function clustersOf(findings: readonly Finding[]): Cluster[] {
    return [...groupBy(findings, (finding) => unitOf(finding).id).values()]
        .map(clusterOf)
        .sort(mostBreaksFirst(({ unit }) => unit.name));
}

function findingsOf(line: ClusterLine): Finding[] {
    return line.type === 'fix' ? line.places.map(({ finding }) => finding) : line.kinds.flatMap(({ findings }) => findings);
}

/**
 * @private
 *
 * The clusters of the findings in `clusters` that `keep` keeps. Each line keeps its key from `clusters`, because a
 * key numbers the lines of a rule, and counting only the kept lines would name another line of `clusters`.
 */
export function narrowClusters(clusters: readonly Cluster[], keep: (finding: Finding) => boolean): Cluster[] {
    const keys = new Map(
        clusters.flatMap(({ lines }) =>
            lines.flatMap((line) => findingsOf(line).map((finding) => [finding, line.key] as const)),
        ),
    );

    const keyOf = (line: ClusterLine): string => {
        const key = keys.get(findingsOf(line)[0]);

        if (key === undefined) {
            throw new Error(`The line ${line.key} has no line in the whole report.`);
        }

        return key;
    };

    return clustersOf([...keys.keys()].filter(keep)).map((cluster) => ({
        ...cluster,
        lines: cluster.lines.map((line) => ({ ...line, key: keyOf(line) })),
    }));
}
