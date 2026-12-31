/**
 * @sw-package framework
 *
 * The project index of the `vuex-migration` codemod: every Vuex module an extension registers with a literal id,
 * its definition, and the verdict whether the codemod can move it to Pinia.
 *
 * The rule needs the whole extension to decide one file: a call in one file may only move to Pinia when every
 * other use of the same module moves too. The index reads every script and template of the source folders once
 * per process and keeps the result, like `getDuplicates()` of `require-global-default-use.js`. The ESLint CLI lints
 * every file before it writes any fix, so the index always reads the files as they were before the run.
 *
 * A module is blocked when its definition, one of its registrations or one of its uses cannot be rewritten one to
 * one. A Vuex access that does not name its module, a template `$store` without a readable module and a file that
 * does not parse block every module, because any of them could be affected.
 */

const fs = require('fs');
const path = require('path');
const { parse } = require('@typescript-eslint/parser');
const { shopwareAliases } = require('./global-calls');
const { propertyName } = require('./member-usage');
const { resolveImport } = require('./resolve-import');
const { withoutTypeCast } = require('./scripts');
const { scriptSpots, templateStoreUses, walkWithParents } = require('./vuex-access');
const { anchorsOf, templateTextOf } = require('./vuex-anchor');
const { readDefinition, usesOf } = require('./vuex-definition');

// The members of a module that each `mapVuex*` helper maps.
const MAP_TARGETS = {
    mapVuexState: 'state',
    mapVuexGetters: 'getters',
    mapVuexMutations: 'mutations',
    mapVuexActions: 'actions',
};
const SCRIPT = /\.(?:[cm]?[jt]s|tsx|vue)$/;
const TEMPLATE = /\.twig$/;
const SKIPPED = /(?:\.spec\.[cm]?[jt]sx?|\.d\.ts)$/;
const SKIPPED_FOLDERS = [
    'node_modules',
    'dist',
    '.shopware',
    '.git',
];
const MAYBE_VUEX = /State|\$store|mapVuex/;

const cache = new Map();

function readSource(file) {
    try {
        return fs.readFileSync(file, 'utf8').replace(/^﻿/, '');
    } catch {
        return null;
    }
}

/** The script and template files below `directory`, the ones the codemod config ignores left out. */
function sourceFiles(directory) {
    const files = [];
    let entries;

    try {
        entries = fs.readdirSync(directory, { withFileTypes: true });
    } catch {
        return files;
    }

    for (const entry of entries) {
        const file = path.join(directory, entry.name);

        if (entry.isDirectory()) {
            const isPublic = entry.name === 'public' && path.basename(directory) === 'Resources';

            if (!SKIPPED_FOLDERS.includes(entry.name) && !isPublic) {
                files.push(...sourceFiles(file));
            }
        } else if ((SCRIPT.test(entry.name) || TEMPLATE.test(entry.name)) && !SKIPPED.test(entry.name)) {
            files.push(file);
        }
    }

    return files;
}

/** The AST of a script or of the script part of a `.vue` file, parsed like the codemod config does. */
function parseFile(file, source) {
    const options = { ecmaVersion: 'latest', sourceType: 'module', range: true, loc: true, filePath: file };

    if (file.endsWith('.vue')) {
        return require('vue-eslint-parser').parseForESLint(source, {
            ...options,
            parser: require('@typescript-eslint/parser'),
            extraFileExtensions: ['.vue'],
        }).ast;
    }

    return parse(source, { ...options, jsx: file.endsWith('.tsx') });
}

/**
 * Builds the index of the scripts and templates below `directories`.
 */
function buildIndex(directories) {
    const parsed = new Map();
    const files = [...new Set(directories.flatMap(sourceFiles))].sort();
    const inSourceFolders = (file) => directories.some((directory) => !path.relative(directory, file).startsWith('..'));
    const blockersOfAll = [];
    const modules = new Map();
    const usesByModule = new Map();

    const parsedFile = (file) => {
        if (!parsed.has(file)) {
            const source = readSource(file);
            let ast = null;

            try {
                ast = source === null ? null : parseFile(file, source);
                walkWithParents(ast, () => {});
            } catch {
                ast = null;
            }

            parsed.set(file, { file, source, ast, anchors: ast && anchorsOf(ast, source) });
        }

        return parsed.get(file);
    };
    // Where a reason applies: the file, the offset to sort by, and an anchor the rule finds the node again with.
    const blocker = (file, node, reason) => ({
        file,
        offset: node.range[0],
        anchor: parsedFile(file).anchors.anchorOf(node),
        reason,
    });

    const moduleEntry = (id) => {
        if (!modules.has(id)) {
            modules.set(id, { id, registrations: [], definition: null, blockers: [] });
        }

        return modules.get(id);
    };
    const addUse = (id, use) => usesByModule.set(id, [...(usesByModule.get(id) ?? []), use]);

    for (const file of files) {
        const source = readSource(file);

        if (source === null || !MAYBE_VUEX.test(source)) {
            continue;
        }

        templateStoreUses(templateTextOf(source)).forEach((use, occurrence) => {
            const location = { file, offset: use.index, anchor: { template: true, occurrence }, template: true };

            if (use.module === null) {
                blockersOfAll.push({ ...location, reason: 'a template uses the Vuex store without naming the module' });
            } else {
                addUse(use.module, { kind: 'template', location: { ...location, reason: 'a template uses it' } });
            }
        });

        if (TEMPLATE.test(file)) {
            continue;
        }

        const { ast } = parsedFile(file);

        if (!ast) {
            blockersOfAll.push({ file, offset: 0, anchor: { start: true }, reason: 'the codemod cannot parse this file' });
            continue;
        }

        for (const spot of scriptSpots(ast, shopwareAliases(ast))) {
            const location = blocker(file, spot.node, spot.reason);

            if (spot.kind === 'unsupported' && spot.module === null) {
                blockersOfAll.push(location);
                continue;
            }

            if (spot.kind === 'register') {
                moduleEntry(spot.module).registrations.push({ file, spot, location });
            }

            addUse(spot.module, { kind: spot.kind, spot, location });
        }
    }

    const definitions = new Map();
    const nestedIn = new Map();
    const resolver = definitionResolver(parsedFile);

    for (const module of modules.values()) {
        for (const registration of module.registrations) {
            const resolved = resolver(registration.file, registration.spot.definition);

            if (resolved.reason) {
                module.blockers.push({ ...registration.location, reason: resolved.reason });
                continue;
            }

            const key = `${resolved.file}:${resolved.node.range[0]}`;

            if (module.definition && module.definition.key !== key) {
                module.blockers.push({
                    ...registration.location,
                    reason: 'it is registered with two different definitions',
                });
                continue;
            }

            module.definition ??= {
                key,
                file: resolved.file,
                node: resolved.node,
                anchor: parsedFile(resolved.file).anchors.anchorOf(resolved.node),
            };
            definitions.set(key, [...new Set([...(definitions.get(key) ?? []), module.id])]);
        }

        if (!module.definition) {
            continue;
        }

        const { file, node } = module.definition;
        const read = readDefinition(node);

        module.definition.read = read;

        for (const problem of read.problems) {
            module.blockers.push(blocker(file, problem.node, problem.reason));
        }

        if (!inSourceFolders(file)) {
            module.blockers.push(blocker(file, node, 'its definition lies outside the source folders'));
        }

        for (const nested of nestedModules(node, file, resolver)) {
            nestedIn.set(nested.key, { id: module.id, location: blocker(file, nested.property, '') });
        }
    }

    for (const module of modules.values()) {
        const key = module.definition?.key;
        const sharedWith = (definitions.get(key) ?? []).filter((id) => id !== module.id);
        const nesting = nestedIn.get(key);
        const { file, node } = module.definition ?? {};

        if (sharedWith.length > 0) {
            module.blockers.push(blocker(file, node, `its definition is also registered as ${sharedWith.join(', ')}`));
        }

        if (nesting) {
            module.blockers.push({ ...nesting.location, reason: `its definition is also a nested module of ${nesting.id}` });
        }

        for (const use of usesByModule.get(module.id) ?? []) {
            const reason = useProblem(use, module.definition?.read);

            if (reason) {
                module.blockers.push({ ...use.location, reason });
            }
        }

        module.unregistered = (usesByModule.get(module.id) ?? []).some((use) => use.kind === 'unregister');
        module.blockers.push(...blockersOfAll);
        module.blockers.sort((a, b) => a.file.localeCompare(b.file) || a.offset - b.offset);
    }

    return { modules, blockersOfAll };
}

/** Why a use of a module cannot be rewritten, or `null`. */
function useProblem(use, definition) {
    if (use.kind === 'template') {
        return use.location.reason;
    }

    const { spot } = use;

    if (spot.kind === 'unsupported') {
        return spot.reason;
    }

    if (!definition) {
        return null;
    }

    const names = (kind) => definition.members[kind].map((member) => member.name);

    switch (spot.kind) {
        case 'commit':
            return names('mutations').includes(spot.name)
                ? null
                : `commit() names ${spot.name}, which is no mutation of the module`;
        case 'dispatch':
            return names('actions').includes(spot.name)
                ? null
                : `dispatch() names ${spot.name}, which is no action of the module`;
        case 'getter':
            return names('getters').includes(spot.name)
                ? null
                : `code reads the getter ${spot.name}, which the module does not declare`;
        case 'get': {
            const key = propertyName(spot.member);

            return definition.state.keys?.includes(key)
                ? null
                : `code reads ${key} from the state, which the state does not declare`;
        }
        case 'map':
            return mapProblem(spot, definition, names);
        default:
            return null;
    }
}

/** Why a `mapVuex*` call cannot become `mapState()` or `mapActions()`, or `null`. */
function mapProblem(spot, definition, names) {
    const kind = MAP_TARGETS[spot.helper];
    const targets = kind === 'state' ? (definition.state.keys ?? []) : names(kind);

    for (const { target, fn } of spot.entries) {
        if (target !== null && !targets.includes(target)) {
            return `${spot.helper}() maps ${target}, which the module does not declare`;
        }

        const [state, getters] = fn?.params ?? [];

        if (getters) {
            return `${spot.helper}() maps a function that reads the getters`;
        }

        if (state && state.type !== 'Identifier') {
            return `${spot.helper}() maps a function that destructures the state`;
        }

        for (const reference of state ? usesOf(fn, state.name).references : []) {
            const member = reference.parent;
            const key = member.type === 'MemberExpression' && member.object === reference ? propertyName(member) : null;

            if (key === null) {
                return `${spot.helper}() maps a function that reads the whole state`;
            }

            if (!targets.includes(key)) {
                return `${spot.helper}() maps a function that reads ${key}, which the state does not declare`;
            }
        }
    }

    return null;
}

/**
 * Follows the second argument of `registerModule()` to the object literal of the definition: inline, a constant of
 * the same file, a default or named import of a relative file, or a member of one of them
 * (`swSubscriptionState.modules.plan`). Returns `{ file, node, source }` or `{ reason }`.
 */
function definitionResolver(parsedFile) {
    const unreadable = { reason: 'the codemod cannot follow its definition to an object literal' };

    const topLevelValue = (ast, name) => {
        for (const statement of ast.body) {
            const declaration = statement.type === 'ExportNamedDeclaration' ? statement.declaration : statement;

            if (declaration?.type === 'VariableDeclaration' && declaration.kind === 'const') {
                const declarator = declaration.declarations.find(
                    (candidate) => candidate.id.type === 'Identifier' && candidate.id.name === name,
                );

                if (declarator?.init) {
                    return declarator.init;
                }
            }
        }

        return null;
    };

    const importOf = (ast, name) => {
        for (const statement of ast.body) {
            const specifier =
                statement.type === 'ImportDeclaration' && statement.importKind !== 'type'
                    ? statement.specifiers.find((candidate) => candidate.local.name === name)
                    : null;

            if (specifier) {
                return { source: statement.source.value, specifier };
            }
        }

        return null;
    };

    const exported = (ast, specifier) => {
        if (specifier.type === 'ImportDefaultSpecifier') {
            return ast.body.find((statement) => statement.type === 'ExportDefaultDeclaration')?.declaration ?? null;
        }

        return specifier.type === 'ImportSpecifier' ? topLevelValue(ast, specifier.imported.name) : null;
    };

    const resolve = (file, expression, depth = 0) => {
        const node = withoutTypeCast(expression);
        const entry = parsedFile(file);

        if (!node || !entry.ast || depth > 10) {
            return unreadable;
        }

        if (node.type === 'ObjectExpression') {
            return { file, node, source: entry.source };
        }

        if (node.type === 'Identifier') {
            const local = topLevelValue(entry.ast, node.name);

            if (local) {
                return resolve(file, local, depth + 1);
            }

            const imported = importOf(entry.ast, node.name);
            const target =
                imported && (resolveImport(file, imported.source) ?? resolveImport(file, `${imported.source}/index`));

            if (!target) {
                return unreadable;
            }

            const targetEntry = parsedFile(target);
            const value = targetEntry.ast && exported(targetEntry.ast, imported.specifier);

            return value ? resolve(target, value, depth + 1) : unreadable;
        }

        if (node.type === 'MemberExpression' && !node.optional) {
            const key = propertyName(node);
            const object = key === null ? unreadable : resolve(file, node.object, depth + 1);

            if (object.reason) {
                return object;
            }

            const property = object.node.properties.findLast(
                (candidate) => candidate.type === 'Property' && !candidate.computed && propertyName(candidate) === key,
            );

            return property ? resolve(object.file, property.value, depth + 1) : unreadable;
        }

        return unreadable;
    };

    return resolve;
}

/** The definitions a definition nests under `modules`, as `{ key, property }`. */
function nestedModules(definition, file, resolve) {
    const modulesProperty = definition.properties.find(
        (property) => property.type === 'Property' && !property.computed && propertyName(property) === 'modules',
    );
    const modulesObject = modulesProperty && withoutTypeCast(modulesProperty.value);

    if (modulesObject?.type !== 'ObjectExpression') {
        return [];
    }

    return modulesObject.properties.flatMap((property) => {
        const resolved = property.type === 'Property' ? resolve(file, property.value) : { reason: 'spread' };

        return resolved.reason ? [] : [{ key: `${resolved.file}:${resolved.node.range[0]}`, property }];
    });
}

/**
 * The index of the extension whose source folders are `directories`, built once per process.
 */
function getVuexIndex(directories) {
    const key = [...directories].sort().join('\0');

    if (!cache.has(key)) {
        cache.set(key, buildIndex(directories.map((directory) => path.resolve(directory))));
    }

    return cache.get(key);
}

/** Forgets every index, so the next call reads the files again. For specs that rewrite files between runs. */
function clearVuexIndexCache() {
    cache.clear();
}

module.exports = {
    getVuexIndex,
    clearVuexIndexCache,
};
