/**
 * @sw-package framework
 *
 * The break check: compares the models of the base and the head commit and reports what changed for plugins.
 * The rules find the changes per unit and flag state. This file decides what each change counts as: a break,
 * a change that a marker announced (see `announcements.ts`), or a change to a private unit. A unit that only
 * one of the commits has is the business of `unit-changes.ts`. The rules only see what such a unit holds under
 * a name that all units share, see `compared-units.ts`.
 */
import { byCodePoint } from '../helpers/code-point-order';
import { perState } from '../model/flag-states';
import type { FlagContext, FlagState } from '../model/flag-states';
import type { Model } from '../model/model';
import { buildModel } from '../read/build-model';
import type { SnapshotOptions } from '../read/build-model';
import type { SourceTree } from '../source/source-tree';
import { announced, announcedBy, UNIT_REMOVAL } from './announcements';
import { comparedUnits } from './compared-units';
import type { ComparedUnit } from './compared-units';
import { FINDING_GROUPS, findingFor, summaryOf } from './finding';
import type { ExplainedFinding, Finding } from './finding';
import { RULES } from './rules';
import type { Detection, Rule } from './rules/rule';
import { unitFindings } from './unit-changes';
import { checkedUnits, UNIT_KINDS } from './units';
import type { CheckedUnit, Units } from './units';

/** What a rule found for one element, with the flag states it found it in. */
interface Found {
    rule: Rule;
    detection: Detection;
    states: FlagState[];
}

/** A finding whose `element` is still the id below its unit. */
interface UnitFinding {
    unit: CheckedUnit;
    finding: ExplainedFinding;
}

/**
 * A unit that one commit has in a flag state and the other has not is no change to its elements. A rule across
 * units judges it all the same, because the name of the element may be gone from every unit with it.
 */
function foundBy(rule: Rule, change: ComparedUnit): Found[] {
    const byElement = new Map<string, Found>();

    (rule.acrossUnits ? change.states.either : change.states.both).forEach((state) => {
        rule.detect(change.baseFacts[state], change.headFacts[state]).forEach((detection) => {
            const key = `${detection.element}\n${detection.variant}`;
            const known = byElement.get(key);

            byElement.set(key, {
                rule,
                detection: known?.detection ?? detection,
                states: [
                    ...(known?.states ?? []),
                    state,
                ],
            });
        });
    });

    return [...byElement.values()];
}

/**
 * A unit that becomes private in the change was public API until then, so its changes still break plugins.
 * A private element of a public unit never was public API. An element that plugin code names without its unit
 * is public API in a private unit too.
 */
function isPrivate({ wasPrivate }: ComparedUnit, detection: Detection): boolean {
    const privateByUnit = wasPrivate && detection.isPublicInPrivateUnit !== true;

    return privateByUnit || detection.isPrivate === true;
}

/**
 * A unit that is gone took its elements with it. The marker that announced its removal announced theirs too,
 * which matters for an element that plugin code names without the unit.
 */
function announcedWithUnit({ detection, states }: Found, change: ComparedUnit, flags: FlagContext) {
    const isGoneWithUnit = detection.isGone === true && states.every((state) => change.states.gone.includes(state));

    return isGoneWithUnit
        ? announcedBy({ ...UNIT_REMOVAL, subject: `The ${change.unit.kind}` }, change.markers, states, flags)
        : undefined;
}

function findingOf(result: Found, change: ComparedUnit, flags: FlagContext): ExplainedFinding {
    const { rule, detection, states } = result;
    const { kind, name } = change.unit;
    const announcedChange =
        announced(detection.announcement, states, change, flags) ?? announcedWithUnit(result, change, flags);
    const judged = announcedChange ?? {
        group: rule.group,
        rule: rule.id,
        ...detection.texts({ unit: name, use: UNIT_KINDS[kind].use(name), states, flags }),
    };

    return findingFor(judged, {
        element: detection.element,
        states,
        isPrivate: isPrivate(change, detection),
        at: detection.at,
        atBase: detection.atBase,
        isGone: detection.isGone,
    });
}

function sameChange(a: Finding, b: Finding): boolean {
    return a.group === b.group && a.rule === b.rule && a.element === b.element && a.states.join() === b.states.join();
}

function reportedOn({ unit, finding }: UnitFinding, reached: UnitFinding[]): ExplainedFinding {
    const alsoAffects = reached.map((other) => other.unit.name).sort(byCodePoint);

    return {
        ...finding,
        element: `${unit.id}/${finding.element}`,
        ...(alsoAffects.length === 0 ? {} : { alsoAffects }),
    };
}

/** The unit that reports a change its chain shares: the owner, and a grouping only when two units share it. */
function reporterOf(owner: UnitFinding, affected: UnitFinding[]): UnitFinding | undefined {
    return UNIT_KINDS[owner.unit.kind].role.is === 'api' || affected.length > 1 ? owner : undefined;
}

/**
 * A unit inherits the elements of its parent: an extend child those of the component it extends, and a service
 * those of its class. A change to the parent shows up in the child too. It is reported once, on the unit closest
 * to the root of the chain that has it, with the units it reaches. A class is no API of its own, so it only
 * reports a change that at least two services share, see `reporterOf`. A child keeps its own finding when its group differs from
 * the one of its parent, such as a public child of a private parent.
 */
function reportedOnce(findings: UnitFinding[]): ExplainedFinding[] {
    const inherited = (reported: UnitFinding): UnitFinding | undefined =>
        findings.find(({ unit, finding }) => unit.id === reported.unit.parent && sameChange(finding, reported.finding));
    const ownerOf = (reported: UnitFinding): UnitFinding => {
        const fromParent = inherited(reported);

        return fromParent === undefined ? reported : ownerOf(fromParent);
    };
    const shared = new Map<UnitFinding, UnitFinding[]>();

    findings.forEach((reported) => {
        const owner = ownerOf(reported);

        shared.set(owner, [...(shared.get(owner) ?? []), reported]);
    });

    return [...shared].flatMap(([owner, reached]) => {
        const affected = reached.filter(({ unit }) => UNIT_KINDS[unit.kind].role.is === 'api');
        const reporter = reporterOf(owner, affected);

        return reporter === undefined
            ? affected.map((reported) => reportedOn(reported, []))
            : [
                  reportedOn(
                      reporter,
                      affected.filter((reported) => reported !== reporter),
                  ),
              ];
    });
}

function inSummaryOrder(a: Finding, b: Finding): number {
    return (
        FINDING_GROUPS.indexOf(a.group) - FINDING_GROUPS.indexOf(b.group) ||
        byCodePoint(a.rule, b.rule) ||
        byCodePoint(a.element, b.element) ||
        byCodePoint(a.states.join(), b.states.join())
    );
}

/** The findings of the rules between two sets of units, each on the unit it is about. */
function findingsBetween(before: Units, after: Units, flags: FlagContext): UnitFinding[] {
    return comparedUnits(before, after).flatMap((change) =>
        RULES.flatMap((rule) => foundBy(rule, change)).map((result) => ({
            unit: change.unit,
            finding: findingOf(result, change, flags),
        })),
    );
}

/**
 * @private
 *
 * Classifies the difference between the base and the head commit, with what a view says about each finding
 * beyond the summary.
 */
export function explainChanges(base: Model, head: Model): ExplainedFinding[] {
    const before = checkedUnits(base);
    const after = checkedUnits(head);

    return [
        ...reportedOnce(findingsBetween(before, after, head.flags)),
        ...unitFindings(before, after, head.flags),
    ].sort(inSummaryOrder);
}

/**
 * Every unit as it is in one flag state, placed in the major state. So the change between two of them is a change
 * behind the major flag, which a marker for the next major announces.
 */
function unitsIn(state: FlagState, units: Units): Units {
    return new Map(
        [...units].map(([id, unit]): [string, CheckedUnit] => [
            id,
            {
                ...unit,
                states: perState((slot) => slot === 'major' && unit.states[state]),
                facts: perState(() => unit.facts[state]),
            },
        ]),
    );
}

/**
 * @private
 *
 * A finding of the flag delta on the unit it is about. `element` of the finding is the id below the unit, empty
 * for a finding about the unit as a whole.
 */
export interface UnitDeltaFinding {
    unitId: string;
    finding: ExplainedFinding;
}

/**
 * @private
 *
 * What switching the major flags on changes for plugins, by the rules that compare two commits. A finding stays
 * on the unit it is about, an extend child included: a plugin that overrides the child needs it there.
 */
export function explainFlagDelta(model: Model): UnitDeltaFinding[] {
    const units = checkedUnits(model);
    const before = unitsIn('current', units);
    const after = unitsIn('major', units);
    const elementFindings = findingsBetween(before, after, model.flags).map(({ unit, finding }) => ({
        unitId: unit.id,
        finding,
    }));
    const wholeUnitFindings = unitFindings(before, after, model.flags).map((finding) => ({
        unitId: finding.element,
        finding: { ...finding, element: '' },
    }));

    return [...elementFindings, ...wholeUnitFindings].sort(
        (a, b) => byCodePoint(a.unitId, b.unitId) || inSummaryOrder(a.finding, b.finding),
    );
}

/**
 * @private
 *
 * Classifies the difference between the base and the head commit.
 */
export function classifyChanges(base: Model, head: Model): Finding[] {
    return explainChanges(base, head).map(summaryOf);
}

/**
 * @private
 *
 * The findings of the change from one source tree to another, with what a view says about each finding beyond
 * the summary. Both trees are read with the same flags, so the two models only differ where the sources do.
 */
export function explainSourceTrees(base: SourceTree, head: SourceTree, options: SnapshotOptions): ExplainedFinding[] {
    return explainChanges(buildModel(base, options), buildModel(head, options));
}
