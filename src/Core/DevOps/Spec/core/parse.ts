import { parse as parseYaml } from 'yaml';
import { STATUSES, type Domain, type Example, type Question, type Rule, type Spec, type SpecStatus } from './model.ts';

export const SPEC_ID_PATTERN = '[A-Z][A-Z0-9]*(?:-[A-Z][A-Z0-9]*)*';

export const EXAMPLE_ID_PATTERN = `${SPEC_ID_PATTERN}-\\d{3}`;

/** Domain, area and file names */
export const NAME_PATTERN = '[a-z0-9]+(?:-[a-z0-9]+)*';

const SPEC_ID = new RegExp(`^${SPEC_ID_PATTERN}$`);
const NAME = new RegExp(`^${NAME_PATTERN}$`);
const HEADING = /^#{1,6}\s/;
const EXAMPLE_HEADING = new RegExp(`^###\\s+(${EXAMPLE_ID_PATTERN})\\b:?\\s*(.*)$`);
const RULE = /^- \*\*(R\d+)\*\*\s*(.*)$/;
const RULE_LINE = /^Rules?:(.*)$/;
const RULE_ID = /\bR\d+\b/g;
const QUESTION = /^\*\*(Q\d+)\*\*\s*(.*)$/;

interface FrontMatter {
    data: Record<string, unknown>;
    body: string;
}

/**
 * Reads a spec file: its front matter, business rules, examples and open questions.
 *
 * - A rule is a list item that starts with its bold ID: `- **R1** Text`.
 * - An open question is a list item of the `## Open questions` section that starts with its bold ID: `- **Q1** Text`.
 * - An example is a level-three heading that starts with its ID: `### ES-PRESETS-001: Title`.
 *   It names its rules on a `Rule: R1` or `Rules: R1, R3` line before the next heading.
 */
export function parseSpec(path: string, domain: string, area: string, content: string, errors: string[]): Spec | null {
    const frontMatter = parseFrontMatter(path, content, errors);

    if (frontMatter === null) {
        return null;
    }

    const { data, body } = frontMatter;
    const { id, status, title } = data;

    if (typeof id !== 'string' || !SPEC_ID.test(id)) {
        errors.push(`${path}: front matter "id" must match ${SPEC_ID_PATTERN}`);

        return null;
    }

    if (typeof status !== 'string' || !(STATUSES as readonly string[]).includes(status)) {
        errors.push(`${path}: front matter "status" must be one of ${STATUSES.join(', ')}`);

        return null;
    }

    if (typeof title !== 'string' || title === '') {
        errors.push(`${path}: front matter "title" is required`);

        return null;
    }

    const exampleErrors: string[] = [];
    const ruleErrors: string[] = [];
    const examples: Example[] = [];
    const rules: Rule[] = [];
    let current: Example | null = null;

    for (const line of body.split(/\r?\n/)) {
        if (HEADING.test(line)) {
            current = null;
            const heading = EXAMPLE_HEADING.exec(line);

            if (heading === null) {
                continue;
            }

            const [, exampleId, exampleTitle] = heading;

            if (!exampleId.startsWith(`${id}-`)) {
                exampleErrors.push(`${path}: example ${exampleId} does not belong to spec ${id}`);
            } else if (examples.some((example) => example.id === exampleId)) {
                exampleErrors.push(`${path}: example ${exampleId} is declared twice`);
            } else {
                current = { id: exampleId, title: exampleTitle.trim(), ruleIds: [] };
                examples.push(current);
            }

            continue;
        }

        const rule = RULE.exec(line);
        if (rule !== null) {
            if (rules.some((existing) => existing.id === rule[1])) {
                ruleErrors.push(`${path}: rule ${rule[1]} is declared twice`);
            } else {
                rules.push({ id: rule[1], text: rule[2].trim() });
            }

            continue;
        }

        const ruleLine = current === null ? null : RULE_LINE.exec(line);
        if (current !== null && ruleLine !== null) {
            for (const ruleId of ruleLine[1].match(RULE_ID) ?? []) {
                if (!current.ruleIds.includes(ruleId)) {
                    current.ruleIds.push(ruleId);
                }
            }
        }
    }

    errors.push(...exampleErrors, ...ruleErrors);

    const declared = new Set(rules.map((rule) => rule.id));
    const named = [...new Set(examples.flatMap((example) => example.ruleIds))];
    for (const ruleId of named.filter((ruleId) => !declared.has(ruleId))) {
        errors.push(`${path}: an example names rule ${ruleId}, which the spec does not declare`);
    }

    return {
        path,
        domain,
        area,
        id,
        title,
        status: status as SpecStatus,
        links: Array.isArray(data.links) ? data.links.filter((link): link is string => typeof link === 'string') : [],
        rules,
        examples,
        openQuestions: openQuestions(path, body, errors),
        body,
    };
}

/**
 * Reads the README.md that registers a domain. Its front matter lists the areas a spec may sit in.
 */
export function parseDomain(path: string, name: string, content: string, errors: string[]): Domain | null {
    const frontMatter = parseFrontMatter(path, content, errors);

    if (frontMatter === null) {
        return null;
    }

    const { data, body } = frontMatter;
    const { title, areas } = data;

    if (typeof title !== 'string' || title === '') {
        errors.push(`${path}: front matter "title" is required`);

        return null;
    }

    if (areas === null || typeof areas !== 'object' || Array.isArray(areas) || Object.keys(areas).length === 0) {
        errors.push(`${path}: front matter "areas" must map each area directory to a description`);

        return null;
    }

    const valid: Record<string, string> = {};
    for (const [area, description] of Object.entries(areas)) {
        if (!NAME.test(area)) {
            errors.push(`${path}: area "${area}" must be kebab-case`);

            continue;
        }

        valid[area] = typeof description === 'string' ? description : '';
    }

    return { name, path, title, areas: valid, body };
}

export function isKebabCase(name: string): boolean {
    return NAME.test(name);
}

function parseFrontMatter(path: string, content: string, errors: string[]): FrontMatter | null {
    const match = /^---\r?\n([\s\S]*?)\r?\n---\r?\n/.exec(content);

    if (match === null) {
        errors.push(`${path}: missing YAML front matter`);

        return null;
    }

    let data: unknown;
    try {
        data = parseYaml(match[1]);
    } catch (error) {
        errors.push(`${path}: invalid front matter: ${(error as Error).message}`);

        return null;
    }

    if (data === null || typeof data !== 'object' || Array.isArray(data)) {
        errors.push(`${path}: front matter must be a map`);

        return null;
    }

    return { data: data as Record<string, unknown>, body: content.slice(match[0].length) };
}

/**
 * The top-level list items of the `## Open questions` section.
 * Each has an ID, so a rule, a review comment or a meeting note can refer to it.
 */
function openQuestions(path: string, body: string, errors: string[]): Question[] {
    const questions: Question[] = [];

    for (const line of sectionLines(body, 'Open questions')) {
        const item = /^- (.+)$/.exec(line);
        if (item === null) {
            continue;
        }

        const question = QUESTION.exec(item[1].trim());
        if (question === null) {
            errors.push(`${path}: the open question "${item[1].trim()}" must start with its ID, for example **Q1**`);
        } else if (questions.some((existing) => existing.id === question[1])) {
            errors.push(`${path}: open question ${question[1]} is declared twice`);
        } else {
            questions.push({ id: question[1], text: question[2].trim() });
        }
    }

    return questions;
}

/**
 * Phrases that argue from how the application works at the time of writing.
 * The list is short on purpose: it only holds phrases that hardly ever describe a need.
 */
const CURRENT_STATE =
    /\b(?:today|currently|nowadays|at the moment|at present|right now|so far|until now|up to now|as of now|no longer|any ?more)\b/gi;

/**
 * The phrases of the `## Goal` section that describe the current state of the application, in the order they appear.
 * A goal states what its user needs, which stays true after the feature shipped.
 */
export function currentStateInGoal(body: string): string[] {
    const phrases = sectionLines(body, 'Goal').flatMap((line) => line.match(CURRENT_STATE) ?? []);

    return [...new Set(phrases.map((phrase) => phrase.toLowerCase()))];
}

/** The lines of a level-two section, without its heading */
function sectionLines(body: string, title: string): string[] {
    const lines: string[] = [];
    let inSection = false;

    for (const line of body.split(/\r?\n/)) {
        if (/^##\s/.test(line)) {
            inSection =
                line
                    .replace(/^##\s+/, '')
                    .trim()
                    .toLowerCase() === title.toLowerCase();
        } else if (inSection) {
            lines.push(line);
        }
    }

    return lines;
}
