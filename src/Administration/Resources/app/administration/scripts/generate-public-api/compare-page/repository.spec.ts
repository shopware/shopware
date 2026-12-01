/**
 * @sw-package framework
 */
import { sourceUrl } from './repository';

const HEAD = 'a'.repeat(40);
const ADMINISTRATION = 'src/Administration/Resources/app/administration';

describe('scripts/generate-public-api/compare-page/repository', () => {
    /** @characterization */
    it('links the line a finding names in the commit', () => {
        expect(sourceUrl(HEAD, { file: 'src/app/sw-card.html.twig', line: 28 })).toBe(
            `https://github.com/shopware/shopware/blob/${HEAD}/${ADMINISTRATION}/src/app/sw-card.html.twig#L28`,
        );
    });

    /**
     * A `#` in a path cut the address of the file short.
     * @regression
     * @see https://github.com/shopware/shopware/pull/23495
     */
    it('keeps a # in the name of a file part of its path', () => {
        expect(sourceUrl(HEAD, { file: 'src/odd#name.js', line: 3 })).toBe(
            `https://github.com/shopware/shopware/blob/${HEAD}/${ADMINISTRATION}/src/odd%23name.js#L3`,
        );
    });
});
