/**
 * @sw-package framework
 */
import { changeUrl, sourceUrl } from './repository';
import './testing/browser-globals';

const BASE = 'b'.repeat(40);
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

    /** The hash is the one of `printf '%s' <path> | shasum -a 256`, the name GitHub gives the file in a diff. */
    it('links the first change of a block in the diff of the two commits, on the side of the commit that has it', async () => {
        const diff = `https://github.com/shopware/shopware/compare/${BASE}..${HEAD}#diff-dccfcacdbe53fd5f58fa51d56d449431df4dd8d50c211e0ecabfb504597fe7d6`;
        const file = 'src/app/sw-card.html.twig';
        const commits = { base: BASE, head: HEAD };
        const kept = { type: ' ', before: 6, after: 6, text: '' } as const;

        await expect(
            changeUrl(commits, {
                file,
                lines: [kept, { type: '+', after: 7, text: '' }, { type: '-', before: 9, text: '' }],
            }),
        ).resolves.toBe(`${diff}R7`);
        await expect(
            changeUrl(commits, {
                file,
                lines: [kept, { type: '-', before: 7, text: '' }, { type: '+', after: 7, text: '' }],
            }),
        ).resolves.toBe(`${diff}L7`);
        await expect(changeUrl(commits, { file, lines: [kept] })).resolves.toBeUndefined();
    });
});
