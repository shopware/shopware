/**
 * @sw-package framework
 *
 * What the pipeline stores for a pull request and the compare page shows: the report of a break check as JSON, and
 * the pointer to the latest run. The page is built from trunk and reads reports of older checkers, so it refuses a
 * version it does not know. Every field the page shows is checked to be text, so the page never trusts the content.
 */
import { FLAG_STATES } from '../model/flag-states';
import { isCommitHash } from '../source/commit-hash';
import type { CommitComparison, DetailedFinding } from './comparison';
import { FINDING_GROUPS } from './finding';

/** @private */
export const REPORT_VERSION = 1;

/** @private */
export interface Report extends CommitComparison {
    version: typeof REPORT_VERSION;
    /** The commit of the checker that wrote the report. */
    checker: string;
    generatedAt: string;
}

/**
 * @private
 *
 * The latest run of the pipeline for a pull request. `none` means that it never reported on the pull request, or
 * that the pointer expired.
 */
export type PullRequestPointer =
    | { state: 'none' }
    | { state: 'building' | 'ready' | 'failed'; base: string; head: string; runUrl: string; updatedAt: string };

/**
 * @private
 *
 * A report that the page can't read.
 */
export class ReportError extends Error {}

/** @private */
export function reportOf(comparison: CommitComparison, checker: string, generatedAt: Date): Report {
    return {
        version: REPORT_VERSION,
        checker,
        ...comparison,
        generatedAt: generatedAt.toISOString(),
    };
}

type Fields = Record<string, unknown>;

const POINTER_STATES = [
    'building',
    'ready',
    'failed',
] as const;

const PLUGIN_LANGUAGES = [
    'twig',
    'javascript',
] as const;

const CODE_LINE_TYPES = [
    ' ',
    '-',
    '+',
    '…',
] as const;

/** The page puts the address of the run into a link, so it must be a page of GitHub. */
const RUN_URL = /^https:\/\/github\.com\/[\w.-]+\/[\w.-]+\/actions\/runs\/\d+(\/[\w/]*)?$/;

function isFields(value: unknown): value is Fields {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function isText(value: unknown): value is string {
    return typeof value === 'string';
}

function isTextList(value: unknown): value is string[] {
    return Array.isArray(value) && value.every(isText);
}

function isOneOf<Value extends string>(options: readonly Value[], value: unknown): value is Value {
    return options.some((option) => option === value);
}

function isNumber(value: unknown): value is number {
    return typeof value === 'number' && Number.isFinite(value);
}

function isOptional(value: unknown, guard: (value: unknown) => boolean): boolean {
    return value === undefined || guard(value);
}

function isSourceLine(value: unknown): boolean {
    return isFields(value) && isText(value.file) && isNumber(value.line);
}

function isPluginExample(value: unknown): boolean {
    return isFields(value) && isOneOf(PLUGIN_LANGUAGES, value.language) && isTextList(value.lines) && isNumber(value.broken);
}

function isDetail(value: unknown): boolean {
    return (
        isFields(value) &&
        isOptional(value.headline, isText) &&
        isOptional(value.atBase, isSourceLine) &&
        isOptional(value.isGone, (isGone) => isGone === true) &&
        isOptional(value.marker, isText) &&
        isOptional(value.example, isPluginExample)
    );
}

function isCodeLine(value: unknown): boolean {
    return (
        isFields(value) &&
        isOneOf(CODE_LINE_TYPES, value.type) &&
        isOptional(value.before, isNumber) &&
        isOptional(value.after, isNumber) &&
        isText(value.text)
    );
}

function isCodeBlock(value: unknown): boolean {
    return isFields(value) && isText(value.file) && Array.isArray(value.lines) && value.lines.every(isCodeLine);
}

function isCode(value: unknown): boolean {
    return isFields(value) && isOptional(value.changed, isCodeBlock) && isOptional(value.fix, isCodeBlock);
}

function isFinding(value: unknown): value is DetailedFinding {
    return (
        isFields(value) &&
        isDetail(value.detail) &&
        isOptional(value.code, isCode) &&
        isOneOf(FINDING_GROUPS, value.group) &&
        [
            value.rule,
            value.element,
            value.explanation,
        ].every(isText) &&
        Array.isArray(value.states) &&
        value.states.every((state) => isOneOf(FLAG_STATES, state)) &&
        [
            value.fix,
            value.possibleRename,
            value.at,
        ].every((field) => field === undefined || isText(field)) &&
        (value.alsoAffects === undefined || isTextList(value.alsoAffects))
    );
}

function isReport(value: Fields): value is Fields & Report {
    const { checker, base, head, majorFlags, generatedAt, findings } = value;

    return (
        [
            checker,
            base,
            head,
        ].every(isCommitHash) &&
        isTextList(majorFlags) &&
        isText(generatedAt) &&
        Array.isArray(findings) &&
        findings.every(isFinding)
    );
}

function isPointer(value: unknown): value is PullRequestPointer {
    if (!isFields(value)) {
        return false;
    }

    const { state, base, head, runUrl, updatedAt } = value;

    return (
        state === 'none' ||
        (isOneOf(POINTER_STATES, state) &&
            [
                base,
                head,
            ].every(isCommitHash) &&
            isText(runUrl) &&
            RUN_URL.test(runUrl) &&
            isText(updatedAt))
    );
}

/** @private */
export function parseReport(value: unknown): Report {
    if (!isFields(value) || value.version !== REPORT_VERSION) {
        throw new ReportError('The stored report has a format this page does not know.');
    }

    if (!isReport(value)) {
        throw new ReportError('The stored report is damaged.');
    }

    return value;
}

/** @private */
export function parsePointer(value: unknown): PullRequestPointer {
    if (!isPointer(value)) {
        throw new ReportError('The stored pointer to the report is damaged.');
    }

    return value;
}
