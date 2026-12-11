/**
 * @sw-package framework
 */

import { CliUsageError, parseCli, parseSelection, renderHelp, resolveCliSelection } from './shared';
import type { CommandSpec, ExtensionToolingProject } from './shared';

const COMMAND: CommandSpec = {
    command: 'admin:setup-extension-tooling',
    description: 'Generate configs for extensions.',
    flags: [
        { name: '--check', description: 'Report what would change, write nothing.' },
        {
            name: '--root-config',
            value: 'required',
            valueName: '<Extension>:<dir>',
            description: 'Bridge a multi-root extension beside one package config.',
        },
        { name: '--project-root', value: 'required', valueName: '<path>', description: 'Shop root to set up.' },
    ],
};

describe('scripts/extensionTooling/cli', () => {
    describe('parseCli', () => {
        it('parses boolean flags and value options', () => {
            const parsed = parseCli(['--check', '--root-config=Swag:.', '--project-root=/srv/shop'], COMMAND);

            expect(parsed.help).toBe(false);
            expect(parsed.flags.has('--check')).toBe(true);
            expect(parsed.values['--root-config']).toBe('Swag:.');
            expect(parsed.values['--project-root']).toBe('/srv/shop');
        });

        it('rejects unknown flags, missing values, values on boolean flags, and positionals', () => {
            const rejected = [
                ['--chekc'],
                ['--root-config'],
                ['--root-config='],
                ['--check=yes'],
                ['SwagPayPal'],
            ];

            for (const argv of rejected) {
                expect(() => parseCli(argv, COMMAND)).toThrow(CliUsageError);
            }

            // The two messages a mistyped invocation must stay actionable on.
            expect(() => parseCli(['--chekc'], COMMAND)).toThrow(
                'Unknown option --chekc. See --help for the available options.',
            );
            expect(() => parseCli(['--root-config='], COMMAND)).toThrow(
                '--root-config requires a value: --root-config=<Extension>:<dir>',
            );
        });

        it('short-circuits on --help / -h without validating the rest', () => {
            expect(parseCli(['--bogus', '--help'], COMMAND).help).toBe(true);
            expect(parseCli(['-h'], COMMAND).help).toBe(true);
        });
    });

    describe('renderHelp', () => {
        it('renders the composer usage with the "--" separator and every declared flag', () => {
            const help = renderHelp(COMMAND);

            expect(help).toContain('composer admin:setup-extension-tooling -- [options]');
            expect(help).toContain('composer swallows options placed before it');
            expect(help).toContain('--check');
            expect(help).toContain('--root-config=<Extension>:<dir>');
            expect(help).toContain('--project-root=<path>');
            expect(help).toContain('-h, --help');
        });
    });
});

function project(name: string, overrides: Partial<ExtensionToolingProject> = {}): ExtensionToolingProject {
    return {
        name,
        technicalNames: [name],
        basePath: `custom/plugins/${name}`,
        vendor: false,
        targets: [
            {
                technicalNames: [name],
                sourcePath: `custom/plugins/${name}/src`,
                adminFolder: `custom/plugins/${name}`,
                bridgePresent: false,
                tsconfig: null,
                eslintConfig: null,
            },
        ],
        ...overrides,
    };
}

describe('scripts/extensionTooling/select parseSelection', () => {
    const projects = [
        project('Alpha'),
        project('Bravo', { vendor: true }),
        project('Charlie'),
        project('Delta', { vendor: true }),
    ];

    it('treats empty input as cancel', () => {
        expect(parseSelection('', projects)).toBe('cancel');
        expect(parseSelection('   ', projects)).toBe('cancel');
    });

    it('selects all with "a" or "all", case-insensitive', () => {
        expect(parseSelection('a', projects)).toBe('all');
        expect(parseSelection('ALL', projects)).toBe('all');
    });

    it('selects only writable (non-vendor) extensions with "w"', () => {
        expect(parseSelection('w', projects)).toEqual({
            names: ['Alpha', 'Charlie'],
        });
    });

    it('errors when "w" is used but every extension is vendor', () => {
        expect(parseSelection('w', [project('Bravo', { vendor: true })])).toEqual({
            error: expect.stringContaining('No writable') as unknown as string,
        });
    });

    it('resolves single numbers and comma lists to names', () => {
        expect(parseSelection('1', projects)).toEqual({ names: ['Alpha'] });
        expect(parseSelection('1,3', projects)).toEqual({
            names: ['Alpha', 'Charlie'],
        });
    });

    it('resolves ranges and de-duplicates into ascending order', () => {
        expect(parseSelection('2-4', projects)).toEqual({
            names: ['Bravo', 'Charlie', 'Delta'],
        });
        expect(parseSelection('3,1,1', projects)).toEqual({
            names: ['Alpha', 'Charlie'],
        });
    });

    it('rejects out-of-range numbers and malformed ranges', () => {
        expect(parseSelection('0', projects)).toEqual({
            error: expect.stringContaining('out of range') as unknown as string,
        });
        expect(parseSelection('5', projects)).toEqual({
            error: expect.stringContaining('out of range') as unknown as string,
        });
        expect(parseSelection('3-1', projects)).toEqual({
            error: expect.stringContaining('out of bounds') as unknown as string,
        });
        expect(parseSelection('1-9', projects)).toEqual({
            error: expect.stringContaining('out of bounds') as unknown as string,
        });
    });

    it('rejects non-numeric tokens', () => {
        expect(parseSelection('abc', projects)).toEqual({
            error: expect.stringContaining('not a number') as unknown as string,
        });
        expect(parseSelection('1,x', projects)).toEqual({
            error: expect.stringContaining('not a number') as unknown as string,
        });
    });
});

describe('scripts/extensionTooling/select resolveCliSelection', () => {
    const messages = { title: 'Pick:', empty: 'Nothing to pick.', fallback: 'Running everything.' };
    let output: string[];

    beforeEach(() => {
        output = [];
        jest.spyOn(console, 'log').mockImplementation((line: string) => output.push(line));
    });

    afterEach(() => {
        jest.restoreAllMocks();
    });

    it('runs the names given via --only and marks them as explicitly named', async () => {
        const candidates = jest.fn(() => [project('Alpha')]);

        await expect(resolveCliSelection({ only: ' Alpha, Bravo ,', all: false, candidates, messages })).resolves.toEqual({
            only: ['Alpha', 'Bravo'],
            explicitOnly: ['Alpha', 'Bravo'],
        });
        expect(candidates).not.toHaveBeenCalled();
        expect(output).toEqual([]);
    });

    it('runs every extension without a notice when --all is given', async () => {
        await expect(resolveCliSelection({ only: undefined, all: true, candidates: () => [], messages })).resolves.toEqual({
            only: undefined,
            explicitOnly: [],
        });
        expect(output).toEqual([]);
    });
});
