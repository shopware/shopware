/**
 * @sw-package framework
 */
import enSnippets from './snippet/en.json';
import deSnippets from './snippet/de.json';
import { NEXUS_ENTRY_POINTS } from './nexus-entry-points';

function snippetExists(snippets: Record<string, unknown>, key: string): boolean {
    return typeof Shopware.Utils.object.get(snippets, key) === 'string';
}

describe('module/sw-nexus/nexus-entry-points', () => {
    /** @characterization */
    it('should give every entry point its own wizard location', () => {
        const locationIds = Object.values(NEXUS_ENTRY_POINTS).map((entryPoint) => entryPoint.locationId);

        expect(new Set(locationIds).size).toBe(locationIds.length);
    });

    /** @characterization */
    it.each(Object.entries(NEXUS_ENTRY_POINTS))('should translate the texts of %s', (_, entryPoint) => {
        const keys = [
            entryPoint.label,
            entryPoint.description,
        ].filter((key): key is string => key !== null);

        keys.forEach((key) => {
            expect(snippetExists(enSnippets, key)).toBe(true);
            expect(snippetExists(deSnippets, key)).toBe(true);
        });
    });
});
