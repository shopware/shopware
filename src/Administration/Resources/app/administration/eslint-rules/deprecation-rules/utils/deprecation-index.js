/**
 * @sw-package framework
 *
 * What the Administration deprecates across files, for the rules that check a use in one file of something another
 * file deprecates. The committed public API snapshot (`public-api/**\/*.api.md`) names the units and their markers;
 * the sources tell which of them report at runtime: a `triggerDeprecationOrThrow()` guard as the first statement of a
 * member, or the `deprecated` option of a component or a prop that the deprecation plugin reads.
 *
 * The index is built once per process, on first use, for the Administration a linted file belongs to: the closest
 * folder above it with `public-api/index.json`.
 *
 * ESLint's `--cache` reuses the result of a file whose content and config are unchanged, so a deprecation added to
 * or removed from another file does not re-lint it. `npm run lint` uses the cache; delete
 * `node_modules/.eslintcache` or pass `--no-cache` to see such a change everywhere.
 *
 * Shape of the index:
 *
 * ```text
 * components  { [name]: Unit }  with  extends, template, inject { [local]: key }, guard, oldUsage
 * services    { [name]: Unit }
 * stores      { [id]: Unit }
 * globals     { [name]: Unit }  'Shopware', 'Shopware.Utils', …
 * byFile      { ['src/…']: Unit[] }  the units whose source or template is that file
 * messages    Message[]
 *
 * Unit     { kind, name, private, deprecated, source, members: { [section]: { [name]: Member } }, … }
 * Member   { deprecated: 'v6.8.0' | null, private: boolean, guard: Guard | null }
 * Guard    { version: 'v6.8.0', message: string | null }
 * OldUsage { version, message, preMajorOnly, optOutProp }
 * Message  { message, kind: 'guard' | 'oldUsage' | 'component' | 'prop', version, file, units: string[] }
 * ```
 *
 * `deprecated` is the version of the marker, `guard` what reports at runtime: a member counts as a use only with one.
 * An old usage is the pre-major rendering a component reports with `_blame: 'author'`, like `sw-popover` without
 * Meteor; `preMajorOnly` says the major never reaches its guard, `optOutProp` names a prop whose truthy value skips it.
 * A message keeps `${…}` for each placeholder of its template literal.
 *
 * The sections are named as in the snapshot: `props`, `data`, `computed`, `methods` and `inject` of a component,
 * `properties` and `methods` of a service or global, `state`, `getters` and `actions` of a store.
 */

const fs = require('fs');
const path = require('path');
const espree = require('espree');
const tsParser = require('@typescript-eslint/parser');
const { majorVersionOf, removingMajors } = require('./flag-conditions');

/** The file whose folder holds a snapshot, which makes the folder above it an Administration root. */
const SNAPSHOT_INDEX = path.join('public-api', 'index.json');

/** The header line of a unit in a report, like `component sw-example  public  js  [deprecated tag:v6.8.0]`. */
const UNIT_HEADER = /^(component|service|store|global)\s+(\S+)\s+(public|private)\b(.*)$/;

/** A line of a unit before its first section, like `  source src/…/index.js`. */
const UNIT_META = /^ {2}(source|template|extends) (\S+)/;

/** A section line of a report, like `computed`. */
const SECTION = /^([a-z][a-z-]*)$/;

/** The sections whose lines are members a use can name. */
const MEMBER_SECTIONS = new Set([
    'props',
    'data',
    'computed',
    'methods',
    'properties',
    'state',
    'getters',
    'actions',
]);

/** The sections whose members are called, so their name ends at the parameter list. */
const CALLED_SECTIONS = new Set([
    'methods',
    'actions',
]);

/** The deprecation marker of a report line, with the major it names. */
const DEPRECATED_MARKER = /\[deprecated tag:(v\d+\.\d+\.\d+)\]/;

/** The private marker of a report line, global to count how often a line carries it. */
const PRIVATE_MARKER = /\[private\]/g;

/** The method of `Shopware.Feature` that reports a deprecated use at runtime. */
const GUARD_NAME = 'triggerDeprecationOrThrow';

/** A `deprecated:` option in a source, which the deprecation plugin reads for a component or a prop. */
const DEPRECATION_OPTION = /\bdeprecated:\s*[{'"`]/;

/** A relative import of a source, like `import { deprecatedMethods } from './deprecated-members';`. */
const RELATIVE_IMPORT = /\bfrom\s+['"](\.{1,2}\/[^'"]+)['"]/g;

/** What a relative import may leave out of the path of the imported source. */
const IMPORT_SUFFIXES = [
    '',
    '.ts',
    '.js',
    '/index.ts',
    '/index.js',
];

/** Keys that only the options of a component have, so the object that holds them is one. */
const COMPONENT_OPTIONS = new Set([
    'template',
    'render',
    'props',
    'data',
    'computed',
    'methods',
    'watch',
    'inject',
    'emits',
    'mixins',
    'extends',
]);

/** Indexes by Administration root, so each process builds an index at most once per root. */
const indexes = new Map();

/** Administration roots by folder of a linted file, `null` for a folder outside of every Administration. */
const roots = new Map();

/**
 * The files below `directory` whose name ends with one of `extensions`.
 */
function filesBelow(directory, extensions) {
    if (!fs.existsSync(directory)) {
        return [];
    }

    return fs
        .readdirSync(directory, { recursive: true })
        .filter((entry) => extensions.some((extension) => entry.endsWith(extension)))
        .map((entry) => path.join(directory, entry));
}

/**
 * A path below `root` as the snapshot writes it, like `src/module/sw-order/index.js`.
 */
function relativePath(root, file) {
    return path.relative(root, file).split(path.sep).join('/');
}

/**
 * Whether the major `a` comes before or with the major `b`, like `v6.8.0` before `v6.9.0`.
 */
function isAtOrBefore(a, b) {
    const left = a.slice(1).split('.').map(Number);
    const right = b.slice(1).split('.').map(Number);
    const difference = left.map((part, position) => part - right[position]).find((delta) => delta !== 0);

    return (difference ?? 0) <= 0;
}

/**
 * The name a member line of a report starts with, like `onSave` for `onSave(): Promise<any>  [deprecated …]`.
 */
function memberNameOf(section, content) {
    if (CALLED_SECTIONS.has(section)) {
        return /^([\w$]+)\(/.exec(content)?.[1] ?? null;
    }

    return /^([\w$]+)\??(?::|\s|$)/.exec(content)?.[1] ?? null;
}

/**
 * A unit as a report header line starts it.
 */
function unitOf(header) {
    const [
        ,
        kind,
        name,
        visibility,
        rest,
    ] = header;

    return {
        kind,
        name,
        private: visibility === 'private',
        deprecated: DEPRECATED_MARKER.exec(rest)?.[1] ?? null,
        // A private unit marks every line `[private]`, a private member in it twice.
        privateMarks: (rest.match(PRIVATE_MARKER) ?? []).length,
        source: null,
        template: null,
        extends: null,
        inject: {},
        members: {},
        guard: null,
        oldUsage: null,
    };
}

/**
 * Adds the member a report line names to its unit. A member with one line per flag state keeps the deprecation marker
 * of the first line, and is private when any line marks it so.
 */
function addMember(unit, section, content) {
    const name = memberNameOf(section, content);

    if (name === null) {
        return;
    }

    const members = unit.members[section] ?? {};
    const known = members[name];

    members[name] = {
        deprecated: known?.deprecated ?? DEPRECATED_MARKER.exec(content)?.[1] ?? null,
        private: (known?.private ?? false) || (content.match(PRIVATE_MARKER) ?? []).length > unit.privateMarks,
        guard: null,
    };
    unit.members[section] = members;
}

/**
 * Adds a line inside a unit: a link to its files or parent, an injection, or a member.
 */
function addLine(unit, section, line) {
    const meta = UNIT_META.exec(line);

    if (section === null && meta) {
        unit[meta[1]] = meta[2];

        return;
    }

    // Deeper lines are nested keys of `data` or the tree of `blocks`.
    if (!line.startsWith('  ') || line.startsWith('   ')) {
        return;
    }

    const content = line.slice(2);

    if (section === 'inject') {
        const [, local, key] = /^(\S+)(?: from (\S+))?/.exec(content) ?? [];

        unit.inject[local] = key ?? local;
    } else if (MEMBER_SECTIONS.has(section)) {
        addMember(unit, section, content);
    }
}

/**
 * The units of a report, from the `text` blocks that hold them.
 */
function unitsOfReport(text) {
    const units = [];

    [...text.matchAll(/```text\n([\s\S]*?)```/g)].forEach(([, block]) => {
        let unit = null;
        let section = null;

        block.split('\n').forEach((line) => {
            const header = UNIT_HEADER.exec(line);

            if (header) {
                unit = unitOf(header);
                section = null;
                units.push(unit);
            } else if (unit && line.trim() !== '') {
                section = SECTION.exec(line)?.[1] ?? section;

                if (!SECTION.test(line)) {
                    addLine(unit, section, line);
                }
            }
        });
    });

    return units;
}

/**
 * The text of a string, a template literal or a concatenation of them, with `${…}` for each placeholder.
 * `null` for any other expression.
 */
function staticText(node) {
    if (node?.type === 'Literal' && typeof node.value === 'string') {
        return node.value;
    }

    if (node?.type === 'TemplateLiteral') {
        return node.quasis.map((quasi) => quasi.value.cooked).join('${…}');
    }

    if (node?.type === 'BinaryExpression' && node.operator === '+') {
        const left = staticText(node.left);
        const right = staticText(node.right);

        return left === null || right === null ? null : left + right;
    }

    return null;
}

/**
 * The name an identifier or a literal key stands for, `null` for any other node.
 */
function keyName(node) {
    if (node?.type === 'Identifier') {
        return node.name;
    }

    return node?.type === 'Literal' ? String(node.value) : null;
}

/**
 * Whether a node is a function of any form, whose body can start with a guard.
 */
function isFunction(node) {
    return [
        'FunctionExpression',
        'ArrowFunctionExpression',
        'FunctionDeclaration',
    ].includes(node?.type);
}

/**
 * The property an object is the value of, like `computed` for `computed: { … }`. `null` for any other object.
 */
function propertyHolding(object) {
    const { parent } = object;

    return parent?.type === 'Property' && parent.value === object ? parent : null;
}

/**
 * The section a property of an object belongs to, like `methods` for a method of a component, `''` for a property of
 * an object that no other property holds.
 */
function sectionOf(property) {
    return keyName(propertyHolding(property.parent)?.key) ?? '';
}

/**
 * `{ name, section }` of the member `fn` is: a method or computed of a component, both accessors of a computed, a
 * function a wrapper like `debounce()` wraps, a class method or accessor, or a named function. `null` otherwise.
 */
function memberOfFunction(fn) {
    const { parent } = fn;

    if (parent.type === 'MethodDefinition') {
        return { name: keyName(parent.key), section: 'class' };
    }

    if (parent.type === 'CallExpression' && propertyHolding(parent)) {
        const property = propertyHolding(parent);

        return { name: keyName(property.key), section: sectionOf(property) };
    }

    if (parent.type === 'Property' && parent.value === fn) {
        const name = keyName(parent.key);
        const computed = propertyHolding(parent.parent);
        const isAccessor = (name === 'get' || name === 'set') && computed !== null;

        return isAccessor
            ? { name: keyName(computed.key), section: sectionOf(computed) }
            : { name, section: sectionOf(parent) };
    }

    if (fn.type === 'FunctionDeclaration') {
        return { name: keyName(fn.id), section: '' };
    }

    return parent.type === 'VariableDeclarator' ? { name: keyName(parent.id), section: '' } : null;
}

/**
 * The member a guard call guards: the one whose function starts with it. `null` for a guard in a later statement.
 */
function guardedMemberOf(call) {
    const statement = call.parent;
    const body = statement?.type === 'ExpressionStatement' ? statement.parent : null;
    const fn = body?.type === 'BlockStatement' ? body.parent : null;

    return isFunction(fn) && body.body[0] === statement ? memberOfFunction(fn) : null;
}

/**
 * Whether the options of a guard call carry `_blame: 'author'`, so it reports on the component that renders the
 * guarded component, like the "old usage" of `sw-popover`.
 */
function blamesAuthor(options) {
    return (
        options?.type === 'ObjectExpression' &&
        options.properties.some((property) => keyName(property.key) === '_blame' && property.value.value === 'author')
    );
}

/**
 * The prop whose truthy value returns before `call` runs, like `useMeteorComponent` for
 * `if (this.useMeteorComponent) { return true; }` right before the guard of an old usage. `null` otherwise.
 */
function optOutPropBefore(call) {
    const statement = call.parent;
    const statements = statement?.parent?.type === 'BlockStatement' ? statement.parent.body : [];
    const previous = statements[statements.indexOf(statement) - 1];
    const test = previous?.type === 'IfStatement' ? previous.test : null;
    const exits = previous?.consequent?.type === 'BlockStatement' && previous.consequent.body[0]?.type === 'ReturnStatement';
    const readsProp = test?.type === 'MemberExpression' && test.object.type === 'ThisExpression' && !test.computed;

    return exits && readsProp ? test.property.name : null;
}

/**
 * The major a `deprecated` option names, like `v6.8.0` for `{ version: 'v6.8.0.0', comment: '…' }`, `'v6.8.0.0'`
 * or `'6.8'`, which the deprecation plugin all turns into the flag `V6_8_0_0`.
 */
function optionVersion(value) {
    const version =
        value.type === 'ObjectExpression'
            ? staticText(value.properties.find((property) => keyName(property.key) === 'version')?.value)
            : staticText(value);

    if (version === null) {
        return null;
    }

    const [
        major,
        minor,
        patch = '0',
        build = '0',
    ] = version.replace(/^v/i, '').split('.');

    return majorVersionOf(`v${major}.${minor}.${patch}.${build}`);
}

/**
 * The facts of one source file that tell which deprecations report at runtime.
 */
function emptyFacts() {
    return { memberGuards: [], componentGuard: null, propGuards: new Map(), oldUsage: null, guardMessages: [] };
}

/**
 * Adds a `triggerDeprecationOrThrow()` call to the facts of its file.
 */
function addGuardCall(facts, call) {
    const [flagNode, messageNode, options] = call.arguments;
    const flag = staticText(flagNode);
    const version = flag ? majorVersionOf(flag) : null;

    if (version === null) {
        return;
    }

    const message = staticText(messageNode);

    if (blamesAuthor(options)) {
        const preMajorOnly = removingMajors(call).some((removing) => isAtOrBefore(removing, version));

        facts.oldUsage = { version, message, preMajorOnly, optOutProp: optOutPropBefore(call) };
        facts.guardMessages.push({ message, kind: 'oldUsage', version });

        return;
    }

    const member = guardedMemberOf(call);

    if (member?.name) {
        facts.memberGuards.push({ ...member, guard: { version, message } });
    }

    facts.guardMessages.push({ message, kind: 'guard', version });
}

/**
 * Adds a `deprecated` option to the facts of its file: the one of the component, or the one of a prop.
 */
function addDeprecationOption(facts, property) {
    const version = optionVersion(property.value);
    const object = property.parent;
    const prop = propertyHolding(object);

    if (version === null) {
        return;
    }

    if (prop && sectionOf(prop) === 'props') {
        facts.propGuards.set(keyName(prop.key), { version, message: null });

        return;
    }

    const isComponent = object.properties.some((other) => COMPONENT_OPTIONS.has(keyName(other.key)));

    if (isComponent) {
        facts.componentGuard = { version, message: null };
    }
}

/**
 * Calls `visit` for every node of a parsed file, with its `parent` set.
 */
function traverse(node, visit, parent = null) {
    node.parent = parent;
    visit(node);

    Object.entries(node).forEach(([key, value]) => {
        if (key === 'parent') {
            return;
        }

        (Array.isArray(value) ? value : [value])
            .filter((child) => typeof child?.type === 'string')
            .forEach((child) => traverse(child, visit, node));
    });
}

/**
 * The program of a source file, `null` when it does not parse.
 */
function parseSource(file, text) {
    const options = { ecmaVersion: 'latest', sourceType: 'module', range: true };

    try {
        return file.endsWith('.ts') ? tsParser.parse(text, options) : espree.parse(text, options);
    } catch {
        return null;
    }
}

/**
 * The facts of a source file, `null` when it holds no guard and no `deprecated` option.
 */
function factsOfSource(file) {
    const text = fs.readFileSync(file, 'utf8');

    if (!text.includes(GUARD_NAME) && !DEPRECATION_OPTION.test(text)) {
        return null;
    }

    const program = parseSource(file, text);

    if (program === null) {
        return null;
    }

    const facts = emptyFacts();

    traverse(program, (node) => {
        const isGuardCall =
            node.type === 'CallExpression' &&
            node.callee.type === 'MemberExpression' &&
            keyName(node.callee.property) === GUARD_NAME;

        if (isGuardCall) {
            addGuardCall(facts, node);
        } else if (
            node.type === 'Property' &&
            keyName(node.key) === 'deprecated' &&
            node.parent?.type === 'ObjectExpression'
        ) {
            addDeprecationOption(facts, node);
        }
    });

    return facts;
}

/**
 * The facts of every source file of the Administration below `root/src` that has any, by path, without specs and
 * mocks: `{ root, facts, imports }`, with `imports` caching what `importedFacts()` finds.
 */
function factsOfSources(root) {
    const facts = new Map();

    filesBelow(path.join(root, 'src'), ['.js', '.ts'])
        .filter((file) => !/\.spec(?:\.|\/)|\/_mocks_\/|\.d\.ts$/.test(file.split(path.sep).join('/')))
        .forEach((file) => {
            const fileFacts = factsOfSource(file);

            if (fileFacts) {
                facts.set(relativePath(root, file), fileFacts);
            }
        });

    return { root, facts, imports: new Map() };
}

/**
 * The guard of the member `name` in a source, from the given sections, or from any section when none are given.
 */
function memberGuardIn(facts, name, sections = null) {
    const found = facts?.memberGuards.find(
        (guarded) => guarded.name === name && (sections === null || sections.includes(guarded.section)),
    );

    return found?.guard ?? null;
}

/**
 * The facts of the sources that `source` imports by a relative path, like `./deprecated-members` of a component that
 * spreads its deprecated members from there.
 */
function importedFacts(sources, source) {
    if (!sources.imports.has(source)) {
        const text = fs.readFileSync(path.join(sources.root, source), 'utf8');
        const imported = [...text.matchAll(RELATIVE_IMPORT)]
            .map(([, specifier]) => path.posix.join(path.posix.dirname(source), specifier))
            .map((base) => IMPORT_SUFFIXES.map((suffix) => sources.facts.get(base + suffix)).find(Boolean))
            .filter(Boolean);

        sources.imports.set(source, imported);
    }

    return sources.imports.get(source);
}

/**
 * The guard of a member of `unit`: in its source, or for a marked member also in a source it imports.
 */
function memberGuardOf(unit, name, member, sources) {
    // A component also has watchers and hooks, whose names can match the name of a member.
    const sections = unit.kind === 'component' ? ['computed', 'methods'] : null;
    const own = memberGuardIn(sources.facts.get(unit.source), name, sections);

    if (own || !member.deprecated || !unit.source) {
        return own;
    }

    return (
        importedFacts(sources, unit.source)
            .map((imported) => memberGuardIn(imported, name))
            .find(Boolean) ?? null
    );
}

/**
 * Sets the runtime guards of a unit and its members, and the old usage of a component, from the facts of the sources.
 */
function applyFacts(unit, sources) {
    const own = sources.facts.get(unit.source);

    Object.entries(unit.members).forEach(([section, members]) => {
        Object.entries(members).forEach(([name, member]) => {
            member.guard =
                section === 'props' ? (own?.propGuards.get(name) ?? null) : memberGuardOf(unit, name, member, sources);
        });
    });

    if (unit.kind !== 'component' || !own) {
        return;
    }

    unit.guard = own.componentGuard;

    if (own.oldUsage) {
        const { optOutProp } = own.oldUsage;
        const isProp = optOutProp !== null && unit.members.props?.[optOutProp] !== undefined;

        unit.oldUsage = { ...own.oldUsage, optOutProp: isProp ? optOutProp : null };
    }
}

/**
 * The units of `index` of every kind, in one list.
 */
function allUnits(index) {
    return [
        index.components,
        index.services,
        index.stores,
        index.globals,
    ].flatMap((units) => Object.values(units));
}

/**
 * The components `name` extends, starting with itself, nearest first. Stops at an unknown name or a loop.
 */
function extendsChain(index, name) {
    const chain = [];

    for (
        let current = index.components[name];
        current && !chain.includes(current);
        current = index.components[current.extends]
    ) {
        chain.push(current);
    }

    return chain;
}

/**
 * The member `name` of a component or the components it extends, nearest first, with the `section` and the `owner`
 * that declares it. `null` when the chain has no such member in `sections`.
 */
function findMember(index, componentName, name, sections = ['computed', 'methods']) {
    for (const component of extendsChain(index, componentName)) {
        for (const section of sections) {
            const member = component.members[section]?.[name];

            if (member) {
                return { ...member, section, owner: component.name };
            }
        }
    }

    return null;
}

/**
 * The `deprecated` option a component has, or inherits from the component it extends, nearest first.
 */
function componentGuardOf(index, name) {
    return extendsChain(index, name).find((component) => component.guard)?.guard ?? null;
}

/**
 * The messages the deprecation plugin builds for the components and props with a `deprecated` option.
 * An extend child reports with its own name, also for what it inherits.
 */
function optionMessages(index) {
    return Object.values(index.components).flatMap((component) => {
        const chain = extendsChain(index, component.name);
        const guard = componentGuardOf(index, component.name);
        const owner = chain.find((unit) => unit.guard);
        const componentMessages = guard
            ? [
                  {
                      message: `The component "${component.name}" is deprecated`,
                      kind: 'component',
                      version: guard.version,
                      file: owner.source,
                  },
              ]
            : [];
        const props = new Set(chain.flatMap((unit) => Object.keys(unit.members.props ?? {})));
        const propMessages = [...props].flatMap((prop) => {
            const found = findMember(index, component.name, prop, ['props']);
            const declaring = index.components[found.owner];

            return found.guard
                ? [
                      {
                          message: `The prop "${prop}" of the component "${component.name}" is deprecated`,
                          kind: 'prop',
                          version: found.guard.version,
                          file: declaring.source,
                      },
                  ]
                : [];
        });

        return [
            ...componentMessages,
            ...propMessages,
        ].map((entry) => ({ ...entry, units: [component.name] }));
    });
}

/**
 * Builds the index of the Administration at `root` from its snapshot and its sources. Use `deprecationIndexFor()`
 * in a rule, which builds it once; this one is for a test that points it at a fixture.
 */
function buildDeprecationIndex(root) {
    const index = { root, components: {}, services: {}, stores: {}, globals: {}, byFile: {}, messages: [] };
    const kinds = { component: 'components', service: 'services', store: 'stores', global: 'globals' };

    filesBelow(path.join(root, 'public-api'), ['.api.md'])
        .flatMap((report) => unitsOfReport(fs.readFileSync(report, 'utf8')))
        .forEach((unit) => {
            index[kinds[unit.kind]][unit.name] = unit;
        });

    const sources = factsOfSources(root);

    allUnits(index).forEach((unit) => {
        applyFacts(unit, sources);

        [
            unit.source,
            unit.template,
        ]
            .filter(Boolean)
            .forEach((file) => {
                index.byFile[file] = [...(index.byFile[file] ?? []), unit];
            });
    });

    sources.facts.forEach((fileFacts, file) => {
        const units = (index.byFile[file] ?? []).map((unit) => unit.name);

        fileFacts.guardMessages.forEach((entry) => index.messages.push({ ...entry, file, units }));
    });
    index.messages.push(...optionMessages(index));

    return index;
}

/**
 * The closest folder at or above `directory` that holds a public API snapshot, `null` when there is none.
 */
function rootAbove(directory) {
    if (!roots.has(directory)) {
        const parent = path.dirname(directory);
        const found = fs.existsSync(path.join(directory, SNAPSHOT_INDEX)) ? directory : null;

        roots.set(directory, found ?? (parent === directory ? null : rootAbove(parent)));
    }

    return roots.get(directory);
}

/**
 * The index of the Administration that `filename` belongs to, built on first use, or `null` for a file outside of
 * every Administration with a snapshot.
 */
function deprecationIndexFor(filename) {
    const root = rootAbove(path.dirname(path.resolve(filename)));

    if (root === null) {
        return null;
    }

    if (!indexes.has(root)) {
        indexes.set(root, buildDeprecationIndex(root));
    }

    return indexes.get(root);
}

module.exports = {
    keyName,
    optionVersion,
    deprecationIndexFor,
    buildDeprecationIndex,
    relativePath,
    findMember,
    componentGuardOf,
    isAtOrBefore,
};
