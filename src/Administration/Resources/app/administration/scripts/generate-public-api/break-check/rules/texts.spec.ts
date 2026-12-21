/**
 * @sw-package framework
 */
import fs from 'node:fs';
import path from 'node:path';
import { CHANGE_PATTERNS } from './texts';

const GUIDELINE = path.resolve(
    __dirname,
    '../../../../../../../../../coding-guidelines/administration/feature-flags-and-deprecations.md',
);

function patternHeadings(markdown: string): string[] {
    const section = markdown.split(/^## /m).find((part) => part.startsWith('Change patterns\n')) ?? '';

    return [...section.matchAll(/^### (?<heading>.+)$/gm)].map((match) => match.groups?.heading ?? '');
}

/**
 * A finding names its change pattern, and the coding guideline explains the pattern under a heading of that name.
 * @behavior
 * @see adr/2026-11-10-administration-public-api-snapshot.md
 */
describe('change patterns', () => {
    /** @behavior */
    it('explains every pattern a finding names in the coding guideline, and no other', () => {
        expect(patternHeadings(fs.readFileSync(GUIDELINE, 'utf8')).sort()).toEqual([...CHANGE_PATTERNS].sort());
    });
});
