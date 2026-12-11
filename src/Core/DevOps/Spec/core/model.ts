/**
 * The model of the behaviour specs under `specs/`, shared by `spec:check` and the spec reader.
 * See coding-guidelines/core/spec-driven-development.md.
 */

export const STATUSES = [
    'exploring',
    'agreed',
    'implemented',
    'retired',
] as const;

export type SpecStatus = (typeof STATUSES)[number];

export interface Rule {
    /** e.g. `R1` */
    id: string;
    /** The first line of the rule, without its ID */
    text: string;
}

export interface Question {
    /** e.g. `Q1` */
    id: string;
    /** The first line of the question, without its ID */
    text: string;
}

export interface Example {
    /** e.g. `ES-PRESETS-001` */
    id: string;
    title: string;
    /** The rules the example names on its `Rule:` or `Rules:` line */
    ruleIds: string[];
}

export interface Spec {
    /** Relative to the project directory */
    path: string;
    domain: string;
    area: string;
    id: string;
    title: string;
    status: SpecStatus;
    links: string[];
    rules: Rule[];
    examples: Example[];
    openQuestions: Question[];
    /** The Markdown after the front matter */
    body: string;
}

export interface Domain {
    name: string;
    /** Path of the domain's README.md, relative to the project directory */
    path: string;
    title: string;
    /** Area directory name => description */
    areas: Record<string, string>;
    body: string;
}

export interface TestReference {
    /** Relative to the project directory */
    path: string;
    line: number;
}

/** What a warning is about, so a consumer does not have to parse its message */
export type WarningKind = 'rule-without-example' | 'example-without-test' | 'goal-names-current-state';

/** Warnings about rules and examples that the reader lists as gaps of their spec */
export const COVERAGE_WARNINGS: ReadonlySet<WarningKind> = new Set(['rule-without-example', 'example-without-test']);

export interface Warning {
    kind: WarningKind;
    message: string;
}

export interface Report {
    domains: Domain[];
    specs: Spec[];
    /** Example ID => tests that reference it */
    references: Record<string, TestReference[]>;
    /** Fail the check */
    errors: string[];
    /** Are shown, but do not fail the check */
    warnings: Warning[];
}

/** Statuses whose specs are checked for coverage */
export function isBinding(status: SpecStatus): boolean {
    return status === 'agreed' || status === 'implemented';
}

export function uncoveredExamples(report: Report, spec: Spec): string[] {
    return spec.examples.map((example) => example.id).filter((id) => !(id in report.references));
}

export function rulesWithoutExample(spec: Spec): string[] {
    const named = new Set(spec.examples.flatMap((example) => example.ruleIds));

    return spec.rules.map((rule) => rule.id).filter((id) => !named.has(id));
}

export function formatReference(reference: TestReference): string {
    return `${reference.path}:${reference.line}`;
}
