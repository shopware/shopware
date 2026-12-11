import type { Report } from '../../core/model.ts';

export function specHref(id: string, target: string | null = null): string {
    return `#/spec/${encodeURIComponent(id)}${target === null ? '' : `/${encodeURIComponent(target)}`}`;
}

export function domainHref(name: string): string {
    return `#/domain/${encodeURIComponent(name)}`;
}

/** Fills the `{path}` and `{line}` placeholders of the configured link template */
export function sourceUrl(template: string, path: string, line?: number): string {
    const withPath = template.replace('{path}', path);

    return line === undefined ? withPath.replace(/(#L|:)?\{line\}/, '') : withPath.replace('{line}', String(line));
}

export function isAbsoluteUrl(href: string): boolean {
    return /^[a-z][a-z0-9+.-]*:/i.test(href);
}

/** Absolute links a spec may contain; anything else, such as `javascript:`, is dropped */
const SAFE_URL = /^(?:https?:|mailto:)/i;

/**
 * Points a link of a spec or domain file at the reader for specs and domains, and at the source otherwise.
 * Returns `null` for an absolute link with a scheme the reader does not follow.
 */
export function linkTarget(href: string, fromFile: string, report: Report, template: string): string | null {
    const trimmed = href.trim();

    if (isAbsoluteUrl(trimmed)) {
        return SAFE_URL.test(trimmed) ? trimmed : null;
    }

    if (trimmed.startsWith('#')) {
        return trimmed;
    }

    const path = resolvePath(fromFile, href.split('#')[0]);
    const spec = report.specs.find((candidate) => candidate.path === path);
    const domain = report.domains.find((candidate) => candidate.path === path);

    if (spec !== undefined) {
        return specHref(spec.id);
    }

    if (domain !== undefined) {
        return domainHref(domain.name);
    }

    if (path === 'specs/README.md') {
        return '#/';
    }

    return sourceUrl(template, path);
}

export function resolvePath(fromFile: string, href: string): string {
    const parts = fromFile.split('/').slice(0, -1);

    for (const segment of href.split('/')) {
        if (segment === '..') {
            parts.pop();
        } else if (segment !== '.' && segment !== '') {
            parts.push(segment);
        }
    }

    return parts.join('/');
}
