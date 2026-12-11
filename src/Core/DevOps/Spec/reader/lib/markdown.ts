import DOMPurify from 'dompurify';
import { marked } from 'marked';
import type { Report, Spec } from '../../core/model.ts';
import { formatReference, isBinding } from '../../core/model.ts';
import { linkTarget, sourceUrl, specHref } from './links.ts';
import type { BadgeVariant } from './report.ts';

/** A place in the rendered Markdown where a Meteor badge gets mounted */
export interface BadgeSlot {
    element: HTMLElement;
    variant: BadgeVariant;
    label: string;
}

/**
 * Renders a spec or domain file to HTML.
 * The files come from any branch someone checks out, so the HTML is sanitized before the reader shows it.
 */
export function renderMarkdown(source: string): string {
    return DOMPurify.sanitize(marked.parse(source, { async: false, gfm: true }));
}

/** Points relative links at the reader for specs and domains, and at the source for any other file */
export function rewriteLinks(container: HTMLElement, fromFile: string, report: Report, template: string): void {
    for (const link of container.querySelectorAll<HTMLAnchorElement>('a[href]')) {
        const target = linkTarget(link.getAttribute('href') ?? '', fromFile, report, template);

        if (target === null) {
            link.removeAttribute('href');
        } else {
            link.setAttribute('href', target);
        }
    }
}

/**
 * Connects the rendered spec with its model: example headings get their tests, rules the examples that name them,
 * and `Rule:` lines link back to their rules. Returns where badges go.
 */
export function enhanceSpecBody(body: HTMLElement, spec: Spec, report: Report, template: string): BadgeSlot[] {
    const slots: BadgeSlot[] = [];
    const binding = isBinding(spec.status);
    const slot = (variant: BadgeVariant, label: string): HTMLElement => {
        const element = document.createElement('span');
        element.className = 'badge-slot';
        slots.push({ element, variant, label });

        return element;
    };

    const examplesByRule = new Map<string, string[]>();
    for (const example of spec.examples) {
        for (const ruleId of example.ruleIds) {
            examplesByRule.set(ruleId, [...(examplesByRule.get(ruleId) ?? []), example.id]);
        }
    }

    // The page header already shows the title.
    const first = body.firstElementChild;
    if (first?.tagName === 'H1' && first.textContent?.trim() === spec.title) {
        first.remove();
    }

    const exampleHeading = new RegExp(`^(${spec.id}-\\d{3})\\b`);
    for (const heading of body.querySelectorAll('h3')) {
        const match = exampleHeading.exec(heading.textContent?.trim() ?? '');
        if (match === null) {
            continue;
        }

        const exampleId = match[1];
        const references = report.references[exampleId] ?? [];
        heading.id = exampleId;
        heading.classList.add('example-heading');
        heading.append(
            references.length > 0
                ? slot('positive', references.length === 1 ? '1 test' : `${references.length} tests`)
                : slot(binding ? 'attention' : 'neutral', 'No test'),
        );

        if (references.length > 0) {
            const tests = document.createElement('div');
            tests.className = 'tests';
            tests.append('Verified by ');
            references.forEach((reference, index) => {
                const link = document.createElement('a');
                link.href = sourceUrl(template, reference.path, reference.line);
                link.title = formatReference(reference);
                link.textContent = `${reference.path.split('/').pop()}:${reference.line}`;
                tests.append(...(index > 0 ? [', ', link] : [link]));
            });
            heading.after(tests);
        }
    }

    for (const item of body.querySelectorAll('li')) {
        const strong = item.querySelector(':scope > strong:first-child, :scope > p:first-child > strong:first-child');
        const ruleId = strong?.textContent?.trim() ?? '';
        if (strong !== null && spec.openQuestions.some((question) => question.id === ruleId)) {
            item.id = `question-${ruleId}`;

            continue;
        }

        if (strong === null || !spec.rules.some((rule) => rule.id === ruleId)) {
            continue;
        }

        item.id = `rule-${ruleId}`;
        item.classList.add('rule');
        const examples = examplesByRule.get(ruleId) ?? [];

        if (examples.length > 0) {
            const links = document.createElement('span');
            links.className = 'rule-examples';
            for (const exampleId of examples) {
                const link = document.createElement('a');
                link.href = specHref(spec.id, exampleId);
                link.textContent = exampleId.slice(spec.id.length + 1);
                link.title = spec.examples.find((example) => example.id === exampleId)?.title ?? exampleId;
                links.append(link);
            }
            strong.after(' ', links);
        } else if (binding) {
            strong.after(' ', slot('attention', 'No example'));
        }
    }

    for (const paragraph of body.querySelectorAll('p')) {
        if (!/^Rules?:/.test(paragraph.textContent?.trim() ?? '')) {
            continue;
        }

        paragraph.classList.add('rule-line');
        paragraph.innerHTML = paragraph.innerHTML.replace(/\bR\d+\b/g, (ruleId) =>
            spec.rules.some((rule) => rule.id === ruleId)
                ? `<a href="${specHref(spec.id, `rule-${ruleId}`)}">${ruleId}</a>`
                : ruleId,
        );
    }

    rewriteLinks(body, spec.path, report, template);

    return slots;
}
