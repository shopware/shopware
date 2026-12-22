/**
 * @sw-package framework
 *
 * Sweeps a small Administration in a temporary folder. ESLint loads its config with a dynamic import, which Jest's
 * module system does not run, so a node subprocess runs the sweep and hands back its result.
 */
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { formatSummary, type SweepResult } from './sweep-major';

/** The Administration, whose `node_modules` and `tsconfig.json` the subprocess loads the runner with. */
const ADMINISTRATION_ROOT = path.resolve(__dirname, '../../..');

/** A small Administration: a component whose deprecations span its script, template and specs. */
const FIXTURE: Record<string, string> = {
    'src/app/sw-example/index.js': `import template from './sw-example.html.twig';
import { loadOld } from './legacy';

export default {
    template,

    computed: {
        /**
         * @private
         * @deprecated tag:v6.8.0 - Will be removed, the select uses its default filter.
         */
        ruleFilterDeprecated() {
            return loadOld();
        },
    },

    methods: {
        load() {
            // @deprecated tag:v6.8.0 - The old loading goes.
            if (Shopware.Feature.isActive('V6_8_0_0')) {
                return this.loadNew();
            }

            return loadOld();
        },

        open() {
            if (this.hasTabs && Shopware.Feature.isActive('V6_8_0_0')) {
                this.openTabs();
            }
        },
    },
};
`,
    'src/app/sw-example/sw-example.html.twig': `{% block sw_example %}
{# @deprecated tag:v6.8.0 - The old select goes. #}
<sw-old-select v-if="!feature.isActive('v6.8.0.0')" :rule-filter="ruleFilterDeprecated" />
<sw-select v-else :rules="rules" />
{% endblock %}
`,
    'src/app/sw-example/sw-example.spec.js': `import { deprecations } from './deprecations';

describe('sw-example', () => {
    it('loads', () => {
        expect(1).toBe(1);
    });

    /**
     * @deprecated tag:v6.8.0 - The old loading goes.
     */
    it.deprecated('v6.8.0.0')('loads the old way', () => {
        expect(deprecations).toHaveTriggered();
    });
});
`,
    'src/app/sw-old/sw-old.spec.js': `describe('sw-old', () => {
    afterEach(() => {});

    it.deprecated('v6.8.0.0')('renders', () => {});
});
`,
    'src/app/sw-example/label.ts': `import type { Entity } from './types';

export function label(entity: Entity): string {
    if (Shopware.Feature.isActive('V6_8_0_0')) {
        return entity.name;
    }

    return entity.label;
}
`,
    'src/app/sw-split/sw-split.spec/setup.js': `jest.mock('./api');
`,
    'src/app/sw-split/sw-split.spec/rendering.spec.js': `import './setup';
`,
    'src/app/sw-shared/sw-shared.spec.js': `import { runSharedTests } from './shared';

runSharedTests();

it.deprecated('v6.8.0.0')('renders the old way', () => {});
`,
    'src/app/sw-cms/sw-cms.spec.js': `import { runSharedTests } from './shared';

runSharedTests();
`,
};

/**
 * A script of `depth` branches of the major, each inside the one before, which the sweep removes one per pass.
 */
function nestedBranches(depth: number): string {
    let body = 'load();';

    for (let level = 0; level < depth; level += 1) {
        body = `if (Shopware.Feature.isActive('V6_8_0_0')) {\n${body}\n}`;
    }

    return `${body}\n`;
}

/**
 * Writes `files` into a new temporary folder and returns that folder.
 */
function writeFixture(files: Record<string, string>): string {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'sweep-major-'));

    Object.entries(files).forEach(([file, text]) => {
        fs.mkdirSync(path.join(root, path.dirname(file)), { recursive: true });
        fs.writeFileSync(path.join(root, file), text);
    });

    return root;
}

/**
 * Runs the sweep of `version` over the `src` folder of `root` in a node subprocess, see the file comment. It loads
 * the runner with ts-node, like `npm run codemod:sweep-major` does.
 */
function runSweep(root: string, version: string): SweepResult | { error: string } {
    const script = `
require('ts-node').register({ transpileOnly: true });
const { sweepMajor } = require(${JSON.stringify(path.join(__dirname, 'sweep-major.ts'))});

sweepMajor({ root: ${JSON.stringify(root)}, version: ${JSON.stringify(version)}, paths: ['src'] })
    .then((result) => process.stdout.write(JSON.stringify(result)))
    .catch((error) => process.stdout.write(JSON.stringify({ error: error.message })));
`;

    return JSON.parse(execFileSync(process.execPath, ['-e', script], { cwd: ADMINISTRATION_ROOT, encoding: 'utf8' })) as
        | SweepResult
        | { error: string };
}

/**
 * The text of a file of the fixture after the sweep.
 */
function read(root: string, file: string): string {
    return fs.readFileSync(path.join(root, file), 'utf8');
}

describe('scripts/codemods/sweep-major', () => {
    let root: string;
    let result: SweepResult;

    beforeAll(() => {
        root = writeFixture(FIXTURE);
        result = runSweep(root, 'v6.8.0') as SweepResult;
    });

    afterAll(() => {
        fs.rmSync(root, { recursive: true, force: true });
    });

    /** @characterization */
    it('keeps the new side of a branch and removes what the major deprecated across passes', () => {
        expect(read(root, 'src/app/sw-example/index.js')).toBe(`import template from './sw-example.html.twig';
import { loadOld } from './legacy';

export default {
    template,

    computed: {
    },

    methods: {
        load() {
            return this.loadNew();
        },

        open() {
            if (this.hasTabs && Shopware.Feature.isActive('V6_8_0_0')) {
                this.openTabs();
            }
        },
    },
};
`);
        expect(read(root, 'src/app/sw-example/sw-example.html.twig')).toBe(`{% block sw_example %}
<sw-select :rules="rules" />
{% endblock %}
`);
    });

    /** @characterization */
    it('parses TypeScript', () => {
        expect(read(root, 'src/app/sw-example/label.ts')).toBe(`import type { Entity } from './types';

export function label(entity: Entity): string {
    return entity.name;
}
`);
    });

    /** @characterization */
    it('removes the deprecated tests', () => {
        expect(read(root, 'src/app/sw-example/sw-example.spec.js')).toBe(`import { deprecations } from './deprecations';

describe('sw-example', () => {
    it('loads', () => {
        expect(1).toBe(1);
    });
});
`);
    });

    /** @characterization */
    it('deletes a spec left without a test', () => {
        expect(fs.existsSync(path.join(root, 'src/app/sw-old/sw-old.spec.js'))).toBe(false);
        expect(result.deletedSpecs).toEqual(['src/app/sw-old/sw-old.spec.js']);
    });

    /** @characterization */
    it('keeps a spec whose calls may still register tests, and lists it once it removed its own', () => {
        expect(read(root, 'src/app/sw-shared/sw-shared.spec.js')).toBe(`import { runSharedTests } from './shared';

runSharedTests();
`);
        expect(result.left.map(({ file }) => file)).toContain('src/app/sw-shared/sw-shared.spec.js');
        expect(result.left.map(({ file }) => file)).not.toContain('src/app/sw-cms/sw-cms.spec.js');
    });

    /** @characterization */
    it('keeps a spec that had no test before and the helpers of a split spec', () => {
        expect(fs.existsSync(path.join(root, 'src/app/sw-split/sw-split.spec/rendering.spec.js'))).toBe(true);
        expect(fs.existsSync(path.join(root, 'src/app/sw-split/sw-split.spec/setup.js'))).toBe(true);
    });

    /** @characterization */
    it('counts what it changed and lists what it left for a person', () => {
        expect(result.applied).toEqual({
            branch: 3,
            member: 1,
            deprecatedTest: 3,
            emptyDescribe: 1,
        });
        expect(result.changedFiles).toEqual([
            'src/app/sw-example/index.js',
            'src/app/sw-example/label.ts',
            'src/app/sw-example/sw-example.html.twig',
            'src/app/sw-example/sw-example.spec.js',
            'src/app/sw-shared/sw-shared.spec.js',
        ]);
        expect(result.unfinished).toEqual([]);
        expect(result.left.map(({ file, line, column, fatal }) => ({ file, line, column, fatal }))).toEqual([
            { file: 'src/app/sw-example/index.js', line: 16, column: 17, fatal: false },
            { file: 'src/app/sw-shared/sw-shared.spec.js', line: 1, column: 1, fatal: false },
            { file: 'src/app/sw-split/sw-split.spec/rendering.spec.js', line: 1, column: 1, fatal: false },
        ]);
        expect(result.left[0].message).toContain('The sweep leaves this branch');
        expect(result.left[1].message).toContain('This spec has no test of its own');
        expect(result.left[2].message).toContain('This spec has no test.');
        expect(formatSummary('v6.8.0', result)).toContain('Swept v6.8.0: 8 changes in 5 files.');
    });

    /** @characterization */
    it('lists the files still changing after its last pass', () => {
        const deepRoot = writeFixture({ 'src/app/sw-deep/index.js': nestedBranches(45) });

        try {
            const deep = runSweep(deepRoot, 'v6.8.0') as SweepResult;

            expect(deep.unfinished).toEqual(['src/app/sw-deep/index.js']);
            expect(formatSummary('v6.8.0', deep)).toContain('Unfinished after 20 passes, run the sweep again: 1');
        } finally {
            fs.rmSync(deepRoot, { recursive: true, force: true });
        }
    });

    /** @characterization */
    it('rejects a version that is no major', () => {
        expect(runSweep(root, '6.8')).toEqual({ error: '"6.8" is no major of the form vX.Y.0, for example v6.8.0.' });
    });
});
