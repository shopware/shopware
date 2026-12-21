/**
 * @sw-package framework
 */

const fs = require('fs');
const os = require('os');
const path = require('path');
const {
    buildDeprecationIndex,
    deprecationIndexFor,
    findMember,
    componentGuardOf,
    isAtOrBefore,
} = require('./deprecation-index');

/** A snapshot and sources of a small Administration, by path below its root. */
const FIXTURE = {
    'public-api/index.json': '{}',
    'public-api/app/sw-base.api.md': `# Component sw-base

\`\`\`text
component sw-base  public  js
  source src/app/sw-base/index.js
  template src/app/sw-base/sw-base.html.twig

inject
  acl
  orderApi from orderService

props
  label?: string  default=null
  legacy?: boolean  default=false  [deprecated tag:v6.8.0]

data
  rows: any  [deprecated tag:v6.8.0]
    nested: any

computed
  oldTotal: any  [deprecated tag:v6.8.0]
  oldTotal: any  [deprecated tag:v6.8.0] [private]
  total: any

methods
  deprecatedOnSave(): any  [deprecated tag:v6.8.0] [private]
  lateGuard(): any  [deprecated tag:v6.8.0]
  onSave(): Promise<any>  [deprecated tag:v6.8.0]
  spreadOld(order: Order): any  [deprecated tag:v6.8.0]
\`\`\`
`,
    'public-api/app/sw-child.api.md': `# Component sw-child

\`\`\`text
component sw-child  public  js
  source src/app/sw-child/index.js
  extends sw-base

methods
  onSave(): any
\`\`\`
`,
    'public-api/app/sw-old.api.md': `# Component sw-old

\`\`\`text
component sw-old  private  ts  [deprecated tag:v6.9.0] [private]
  source src/app/sw-old/index.ts

props
  useNew?: boolean  default=false  [private]
\`\`\`
`,
    'public-api/core/foo-service.api.md': `# Service fooService

\`\`\`text
service fooService  public
  source src/core/foo.service.ts

methods
  load(): Promise<any>  [deprecated tag:v6.9.0]
\`\`\`
`,
    'src/app/sw-base/index.js': `
import { spreadMethods } from './deprecated-members';

export default {
    deprecated: { version: 'v6.8.0.0', comment: 'Use sw-new instead.' },
    props: {
        legacy: { type: Boolean, deprecated: '6.8' },
    },
    computed: {
        oldTotal: {
            get() {
                Shopware.Feature.triggerDeprecationOrThrow('V6_8_0_0', \`\${this.name}.oldTotal is deprecated.\`);
                return 1;
            },
        },
    },
    methods: {
        ...spreadMethods,
        onSave() {
            Shopware.Feature.triggerDeprecationOrThrow('V6_8_0_0', 'sw-base.onSave() is deprecated.');
        },
        lateGuard() {
            const value = 1;
            Shopware.Feature.triggerDeprecationOrThrow('V6_8_0_0', 'sw-base.lateGuard() is deprecated.');
            return value;
        },
    },
};
`,
    'src/app/sw-base/deprecated-members.js': `
export const spreadMethods = {
    spreadOld() {
        Shopware.Feature.triggerDeprecationOrThrow('V6_8_0_0', 'sw-base.spreadOld() is ' + 'deprecated.');
    },
};
`,
    'src/app/sw-child/index.js': 'export default { extends: "sw-base", methods: { onSave() {} } };',
    'src/app/sw-old/index.ts': `
export default {
    computed: {
        isNew(): boolean {
            if (this.useNew) {
                return true;
            }
            Shopware.Feature.triggerDeprecationOrThrow('V6_9_0_0', 'The old usage of "sw-old" is deprecated.', {
                _blame: 'author',
            });
            return false;
        },
    },
};
`,
    'src/core/foo.service.ts': `
export default class FooService {
    load(): Promise<unknown> {
        Shopware.Feature.triggerDeprecationOrThrow('V6_9_0_0', 'fooService.load() is deprecated.');
        return Promise.resolve();
    }
}
`,
    'src/core/helper/legacy.helper.ts': `
export function legacy(): void {
    Shopware.Feature.triggerDeprecationOrThrow('V6_8_0_0', 'legacy() is deprecated.');
}
`,
    'src/app/sw-base/index.spec.js': "Shopware.Feature.triggerDeprecationOrThrow('V6_8_0_0', 'From a spec.');",
};

/**
 * Writes the fixture below a new temporary folder and returns that folder.
 */
function writeFixture() {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'deprecation-index-'));

    Object.entries(FIXTURE).forEach(([file, content]) => {
        fs.mkdirSync(path.dirname(path.join(root, file)), { recursive: true });
        fs.writeFileSync(path.join(root, file), content);
    });

    return root;
}

describe('deprecation-index', () => {
    let root;
    let index;

    beforeAll(() => {
        root = writeFixture();
        index = buildDeprecationIndex(root);
    });

    afterAll(() => {
        fs.rmSync(root, { recursive: true, force: true });
    });

    /** @characterization */
    it('reads the units of the snapshot with their files, parent and injections', () => {
        expect(Object.keys(index.components)).toEqual([
            'sw-base',
            'sw-child',
            'sw-old',
        ]);
        expect(index.components['sw-base']).toMatchObject({
            kind: 'component',
            private: false,
            deprecated: null,
            source: 'src/app/sw-base/index.js',
            template: 'src/app/sw-base/sw-base.html.twig',
            inject: { acl: 'acl', orderApi: 'orderService' },
        });
        expect(index.components['sw-child'].extends).toBe('sw-base');
        expect(index.components['sw-old']).toMatchObject({ private: true, deprecated: 'v6.9.0' });
        expect(index.services.fooService.source).toBe('src/core/foo.service.ts');
    });

    /** @characterization */
    it('reads the markers of members, once per member and without nested keys', () => {
        const { members } = index.components['sw-base'];

        expect(members.props.legacy).toMatchObject({ deprecated: 'v6.8.0', private: false });
        expect(members.computed.oldTotal).toMatchObject({ deprecated: 'v6.8.0', private: true });
        expect(members.methods.deprecatedOnSave).toMatchObject({ deprecated: 'v6.8.0', private: true });
        expect(Object.keys(members.data)).toEqual(['rows']);
        expect(index.components['sw-old'].members.props.useNew.private).toBe(false);
    });

    /** @characterization */
    it('takes the guard of a member from the first statement of its function', () => {
        const { members } = index.components['sw-base'];

        expect(members.methods.onSave.guard).toEqual({ version: 'v6.8.0', message: 'sw-base.onSave() is deprecated.' });
        expect(members.computed.oldTotal.guard).toEqual({ version: 'v6.8.0', message: '${…}.oldTotal is deprecated.' });
        expect(members.methods.lateGuard.guard).toBeNull();
        expect(members.methods.deprecatedOnSave.guard).toBeNull();
        expect(index.services.fooService.members.methods.load.guard).toEqual({
            version: 'v6.9.0',
            message: 'fooService.load() is deprecated.',
        });
    });

    /** @characterization */
    it('finds the guard of a member spread from a source the component imports', () => {
        expect(index.components['sw-base'].members.methods.spreadOld.guard).toEqual({
            version: 'v6.8.0',
            message: 'sw-base.spreadOld() is deprecated.',
        });
    });

    /** @characterization */
    it('reads the deprecated option of a component and of a prop', () => {
        expect(index.components['sw-base'].guard).toEqual({ version: 'v6.8.0', message: null });
        expect(index.components['sw-base'].members.props.legacy.guard).toEqual({ version: 'v6.8.0', message: null });
        expect(componentGuardOf(index, 'sw-child')).toEqual({ version: 'v6.8.0', message: null });
        expect(componentGuardOf(index, 'sw-old')).toBeNull();
    });

    /** @characterization */
    it('reads an old usage with the prop that opts out of it', () => {
        expect(index.components['sw-old'].oldUsage).toEqual({
            version: 'v6.9.0',
            message: 'The old usage of "sw-old" is deprecated.',
            preMajorOnly: false,
            optOutProp: 'useNew',
        });
    });

    /** @characterization */
    it('finds a member through the extends chain, nearest first', () => {
        expect(findMember(index, 'sw-child', 'onSave')).toMatchObject({ owner: 'sw-child', guard: null });
        expect(findMember(index, 'sw-child', 'oldTotal')).toMatchObject({ owner: 'sw-base', section: 'computed' });
        expect(findMember(index, 'sw-child', 'legacy', ['props'])).toMatchObject({ owner: 'sw-base' });
        expect(findMember(index, 'sw-child', 'missing')).toBeNull();
    });

    /** @characterization */
    it('maps each source and template to its units', () => {
        expect(index.byFile['src/app/sw-base/sw-base.html.twig'].map((unit) => unit.name)).toEqual(['sw-base']);
        expect(index.byFile['src/core/foo.service.ts'].map((unit) => unit.name)).toEqual(['fooService']);
    });

    /** @characterization */
    it('lists the messages of every guard and option with the file that emits them, without specs', () => {
        expect(index.messages).toEqual(
            expect.arrayContaining([
                {
                    message: 'sw-base.onSave() is deprecated.',
                    kind: 'guard',
                    version: 'v6.8.0',
                    file: 'src/app/sw-base/index.js',
                    units: ['sw-base'],
                },
                {
                    message: 'The old usage of "sw-old" is deprecated.',
                    kind: 'oldUsage',
                    version: 'v6.9.0',
                    file: 'src/app/sw-old/index.ts',
                    units: ['sw-old'],
                },
                {
                    message: 'legacy() is deprecated.',
                    kind: 'guard',
                    version: 'v6.8.0',
                    file: 'src/core/helper/legacy.helper.ts',
                    units: [],
                },
                {
                    message: 'The component "sw-child" is deprecated',
                    kind: 'component',
                    version: 'v6.8.0',
                    file: 'src/app/sw-base/index.js',
                    units: ['sw-child'],
                },
                {
                    message: 'The prop "legacy" of the component "sw-child" is deprecated',
                    kind: 'prop',
                    version: 'v6.8.0',
                    file: 'src/app/sw-base/index.js',
                    units: ['sw-child'],
                },
            ]),
        );
        expect(index.messages.map((entry) => entry.message)).not.toContain('From a spec.');
    });

    /** @characterization */
    it('builds the index once for the closest folder with a snapshot above a file', () => {
        const filename = path.join(root, 'src/app/sw-base/index.js');

        expect(deprecationIndexFor(filename).root).toBe(root);
        expect(deprecationIndexFor(filename)).toBe(deprecationIndexFor(path.join(root, 'src/core/foo.service.ts')));
        expect(deprecationIndexFor(path.join(os.tmpdir(), 'outside', 'file.js'))).toBeNull();
    });
});

describe('isAtOrBefore', () => {
    /** @characterization */
    it.each([
        ['v6.8.0', 'v6.8.0', true],
        ['v6.8.0', 'v6.9.0', true],
        ['v6.9.0', 'v6.8.0', false],
        ['v6.10.0', 'v6.9.0', false],
    ])('%s is at or before %s: %s', (a, b, expected) => {
        expect(isAtOrBefore(a, b)).toBe(expected);
    });
});
