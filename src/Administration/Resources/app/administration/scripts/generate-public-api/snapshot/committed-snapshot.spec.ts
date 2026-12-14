/**
 * @sw-package framework
 *
 * The snapshot in `public-api/` is committed, so a change to the public API shows up in the diff of its pull
 * request. That only holds while the committed files match the sources.
 */
import { ADMINISTRATION_ROOT } from '../source/checkout';
import { generateCurrentSnapshot, readCommittedSnapshot } from './committed-snapshot';
import { GENERATE_COMMAND } from './report-outline';

interface Index {
    components: Record<string, { blocks: string[] }>;
    positionIdentifiers: Record<string, string[]>;
    dataSets: Record<string, string[]>;
    routes: Record<string, string[]>;
    navigation: Record<string, string[]>;
    snippets: Record<string, string[]>;
    filters: Record<string, string[]>;
    directives: Record<string, string[]>;
    privileges: Record<string, string[]>;
}

/** The names that extensions use without naming a component, so the test names every one that is gone. */
const NAMES: { names: string; of: (index: Index) => string[]; goneFrom: string; consequence: string }[] = [
    {
        names: 'blocks',
        of: ({ components }) => Object.values(components).flatMap(({ blocks }) => blocks),
        goneFrom: 'the templates',
        consequence: 'extensions that override them stop rendering',
    },
    {
        names: 'position identifiers',
        of: ({ positionIdentifiers }) => Object.keys(positionIdentifiers),
        goneFrom: 'the templates',
        consequence: 'what extensions add there through the Extension SDK is no longer rendered',
    },
    {
        names: 'data sets',
        of: ({ dataSets }) => Object.keys(dataSets),
        goneFrom: 'the scripts',
        consequence: 'extensions that read them through the Extension SDK receive no data',
    },
    {
        names: 'routes',
        of: ({ routes }) => Object.keys(routes),
        goneFrom: 'the modules',
        consequence: 'plugin code that opens them or links to them finds no route',
    },
    {
        names: 'navigation ids',
        of: ({ navigation }) => Object.keys(navigation),
        goneFrom: 'the modules',
        consequence: 'plugin navigation entries below them lose their place in the main menu',
    },
    {
        names: 'snippet keys',
        of: ({ snippets }) => Object.keys(snippets),
        goneFrom: 'the English snippet files',
        consequence: 'plugin code that translates them shows the key instead of a text',
    },
    {
        names: 'filters',
        of: ({ filters }) => Object.keys(filters),
        goneFrom: 'the filter registry',
        consequence: 'plugin code that calls them through Shopware.Filter.getByName throws at runtime',
    },
    {
        names: 'directives',
        of: ({ directives }) => Object.keys(directives),
        goneFrom: 'the directive registry',
        consequence: 'plugin templates that use them fail to resolve them',
    },
    {
        names: 'ACL privileges',
        of: ({ privileges }) => Object.keys(privileges),
        goneFrom: 'the privilege mappings',
        consequence: 'plugin roles that depend on them no longer get their privileges',
    },
];

function indexOf(files: Record<string, string>): Index {
    return JSON.parse(files['index.json']) as Index;
}

describe('scripts/generate-public-api/snapshot/committed-snapshot', () => {
    let files: Record<string, string>;
    let committed: Record<string, string>;

    beforeAll(() => {
        files = generateCurrentSnapshot().files;
        committed = readCommittedSnapshot().files;
    });

    it.each(NAMES)('still has all $names of the committed snapshot', ({ names, of, goneFrom, consequence }) => {
        const current = new Set(of(indexOf(files)));
        const removed = [...new Set(of(indexOf(committed)))].filter((name) => !current.has(name)).sort();

        expect(
            removed,
            `Breaking change detected! These ${names} are gone from ${goneFrom}, so ${consequence}. ` +
                `Keep them, or deprecate them first. Regenerating the snapshot with \`${GENERATE_COMMAND}\` ` +
                'only silences this test.',
        ).toEqual([]);
    });

    it('matches the Administration sources', () => {
        const stale = [...new Set([...Object.keys(files), ...Object.keys(committed)])]
            .filter((file) => files[file] !== committed[file])
            .sort();

        expect(stale, `The snapshot in public-api/ is stale. Run \`${GENERATE_COMMAND}\` and commit the result.`).toEqual(
            [],
        );
    });

    it('contains nothing that differs between two checkouts', () => {
        const machineSpecific = Object.entries(files)
            .filter(
                ([file, content]) => content.includes(ADMINISTRATION_ROOT) || content.includes('\r') || file.includes('\\'),
            )
            .map(([file]) => file);

        expect(machineSpecific).toEqual([]);
    });
});
