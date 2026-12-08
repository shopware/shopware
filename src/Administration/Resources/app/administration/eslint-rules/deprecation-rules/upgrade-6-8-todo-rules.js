/**
 * @sw-package framework
 *
 * All 22 comment-only 6.8 upgrade codemods, built from `upgrade-6-8-todo-data.js`
 * with `createTodoRule`. Simple rules need only their data table; rules that match
 * extra AST shapes attach a focused `visitors` / `templateVisitors` hook below.
 */

const fs = require('fs');
const path = require('path');
const { builtinModules } = require('module');
const { createTodoRule } = require('./upgrade-helpers/create-todo-rule');
const {
    TODO_PREFIX,
    walk,
    stringValue,
    elementName,
    attributeName,
    findAttribute,
    findOverrides,
    declaredMembers,
    thisMemberName,
    propertyName,
    returnedObject,
    isFactoryContainer,
    targetsOfTemplate,
} = require('./upgrade-helpers/helpers');
const DATA = require('./upgrade-6-8-todo-data');

const toKebab = (name) => name.replace(/([a-z0-9])([A-Z])/g, '$1-$2').toLowerCase();
const toCamel = (name) => name.replace(/-([a-z])/g, (_, letter) => letter.toUpperCase());
const isObjectOf = (parent, node) => parent?.type === 'MemberExpression' && parent.object === node;
const isCalleeOf = (parent, node) => parent?.type === 'CallExpression' && parent.callee === node;

// --- Vite 8 CommonJS package lookup ---

const ADMINISTRATION_ROOT = path.resolve(__dirname, '..', '..');
const manifests = new Map();

function readManifest(file) {
    if (!manifests.has(file)) {
        let manifest = null;
        try {
            manifest = JSON.parse(fs.readFileSync(file, 'utf8'));
        } catch {
            // Missing or unreadable manifest: treat package as unknown.
        }
        manifests.set(file, manifest);
    }
    return manifests.get(file);
}

function hasEsmTarget(exportsField) {
    if (typeof exportsField === 'string') return /\.mjs$/.test(exportsField);
    if (Array.isArray(exportsField)) return exportsField.some(hasEsmTarget);
    if (exportsField && typeof exportsField === 'object') {
        return (
            Object.keys(exportsField).some((k) => k === 'import' || k === 'module') ||
            Object.values(exportsField).some(hasEsmTarget)
        );
    }
    return false;
}

function importsCommonJs(specifier, directory, data) {
    if (specifier.includes('?') || data.ignoredSpecifiers.test(specifier)) return false;
    const parts = specifier.split('/');
    const pkgLen = specifier.startsWith('@') ? 2 : 1;
    if (parts.length < pkgLen || parts.slice(0, pkgLen).some((p) => p === '')) return false;
    const name = parts.slice(0, pkgLen).join('/');
    const subpath = parts.slice(pkgLen).join('/');
    if (!name || builtinModules.includes(name) || name.startsWith('@types/') || /\.m[jt]s$/.test(subpath) || data.assetSubpath.test(subpath)) {
        return false;
    }

    const candidates = [];
    for (let cur = path.resolve(directory); ; cur = path.dirname(cur)) {
        candidates.push(path.join(cur, 'node_modules', name, 'package.json'));
        if (path.dirname(cur) === cur) break;
    }
    candidates.push(path.join(ADMINISTRATION_ROOT, 'node_modules', name, 'package.json'));

    let manifest = null;
    for (const candidate of candidates) {
        manifest = readManifest(candidate);
        if (manifest) break;
    }
    if (!manifest) return false;
    if (/\.cjs$/.test(subpath)) return true;
    if (manifest.type === 'module' || manifest.module || manifest['jsnext:main'] || manifest.es2015) return false;
    if (typeof manifest.main === 'string' && /\.mjs$/.test(manifest.main)) return false;
    return !hasEsmTarget(manifest.exports);
}

// --- Vuex helpers ---

function splitVuexPath(p) {
    const idx = p ? p.lastIndexOf('/') : -1;
    return idx > 0 ? { module: p.slice(0, idx), name: p.slice(idx + 1) } : { module: null, name: p ?? null };
}

function vuexRest(node) {
    return isObjectOf(node.parent, node) && !node.parent.computed && node.parent.property.type === 'Identifier'
        ? `.${node.parent.property.name}`
        : '';
}

function vuexShape(access) {
    const key = propertyName(access);
    const call = isCalleeOf(access.parent, access) ? access.parent : null;
    const arg = call ? stringValue(call.arguments[0]) : null;
    switch (key) {
        case 'get':
            return call ? { kind: 'get', module: arg, rest: vuexRest(call) } : { kind: 'other' };
        case 'state':
            return isObjectOf(access.parent, access)
                ? { kind: 'get', module: propertyName(access.parent), rest: vuexRest(access.parent) }
                : { kind: 'other' };
        case 'getters':
            return { kind: 'getter', ...splitVuexPath(isObjectOf(access.parent, access) ? propertyName(access.parent) : null) };
        case 'commit':
        case 'dispatch':
            return { kind: key, ...splitVuexPath(arg) };
        case 'registerModule':
        case 'unregisterModule':
            return { kind: key, module: arg };
        case 'watch':
        case 'subscribe':
        case 'subscribeAction':
        case 'list':
            return { kind: key };
        default:
            return { kind: 'other' };
    }
}

// --- Custom visitor hooks for the rules that need extra AST checks ---

const CUSTOM_HOOKS = {
    'no-removed-service-methods': (data) => ({
        visitors: (_context, api) => ({
            ImportSpecifier(node) {
                const imported = node.imported.name ?? node.imported.value;
                const entry = data.namedImports.find(
                    (c) => c.source === node.parent.source.value && c.name === imported,
                );
                if (entry) api.todo(node.parent, entry.message);
            },
        }),
    }),

    'no-legacy-rule-conditions': (data) => ({
        visitors: (_context, api) => ({
            Property(node) {
                const message = propertyName(node) === 'component' ? data.components[stringValue(node.value)] : undefined;
                if (message) api.todo(node, message);
            },
        }),
    }),

    'no-removed-mail-template-api': (data) => ({
        templateVisitors: (_context, api) => ({
            VElement(node) {
                if (data.searchTermTags.includes(elementName(node)) && findAttribute(node, 'search-term')) {
                    api.todo(node, data.searchTermAttributeMessage, 'template');
                }
            },
        }),
    }),

    'no-worker-notification': (data) => ({
        visitors: (_context, api) => ({
            MemberExpression(node) {
                const name = propertyName(node);
                if (name === data.containerFactory && isFactoryContainer(node.object)) api.todo(node, data.containerMessage);
                else if (name === data.configKey) api.todo(node, data.configMessage);
            },
            Property(node) {
                if (propertyName(node) === data.configKey) api.todo(node, data.configMessage);
            },
        }),
    }),

    'no-order-detail-loading-members': (data) => ({
        templateVisitors: (context, api) => ({
            VElement(node) {
                if (elementName(node) !== 'router-view' || !targetsOfTemplate(context).includes('sw-order-detail')) return;
                const hasRemoved = node.startTag.attributes.some((attr) => {
                    if (!attr.directive) return data.routerView.attributes.includes(toKebab(attr.key.rawName ?? attr.key.name));
                    const arg = attr.key.argument;
                    if (arg?.type !== 'VIdentifier') return false;
                    const name = toKebab(arg.rawName ?? arg.name);
                    const key = attr.key.name.name === 'on' ? `@${name}` : attr.key.name.name === 'bind' ? name : null;
                    return data.routerView.attributes.includes(key);
                });
                if (hasRemoved) api.todo(node, data.routerView.message, 'template');
            },
        }),
    }),

    'no-system-config-config': (data) => ({
        visitors: (_context, api) => {
            const { service, method } = data.decorator;
            const decorated = [];
            const receivers = [`this.${service}`, `Service(${service})`, service];
            return {
                CallExpression(node) {
                    const callee = api.memberPath(node.callee);
                    const fn = node.arguments[1];
                    if (
                        callee &&
                        /(^|\.)addServiceProviderDecorator$/.test(callee) &&
                        stringValue(node.arguments[0]) === service &&
                        fn &&
                        ['FunctionExpression', 'ArrowFunctionExpression'].includes(fn.type) &&
                        fn.params[0]?.type === 'Identifier'
                    ) {
                        decorated.push({ name: fn.params[0].name, fn });
                    }
                },
                AssignmentExpression(node) {
                    const target = node.left;
                    if (target.type !== 'MemberExpression' || propertyName(target) !== method) return;
                    const isDecorated =
                        target.object.type === 'Identifier' &&
                        decorated.some(({ name, fn }) => name === target.object.name && fn.range[0] <= target.object.range[0] && target.object.range[1] <= fn.range[1]);
                    if (isDecorated || receivers.includes(api.memberPath(target.object))) api.todo(node, data.decorator.message);
                },
            };
        },
    }),

    'no-product-advanced-mode': (data) => {
        const messages = new Map(data.members.map((e) => [e.name, e.message]));
        const unique = new Set(data.members.filter((e) => e.unique).map((e) => e.name));
        const isStoreCall = (node) =>
            node.type === 'CallExpression' &&
            node.callee.type === 'MemberExpression' &&
            !node.callee.computed &&
            node.callee.property.name === 'get' &&
            stringValue(node.arguments[0]) === data.store.id;
        return {
            visitors: (_context, api) => ({
                MemberExpression(node) {
                    const name = propertyName(node);
                    if (!name || node.object.type === 'ThisExpression') return;
                    if (data.store.members.includes(name) && (isStoreCall(node.object) || unique.has(name))) {
                        api.todo(node, messages.get(name));
                    }
                    if (name === data.store.loadingKey && node.object.type === 'MemberExpression' && propertyName(node.object) === 'loading') {
                        api.todo(node, data.store.loadingMessage);
                    }
                },
                CallExpression(node) {
                    const [arg] = node.arguments;
                    if (
                        node.callee.type === 'MemberExpression' &&
                        propertyName(node.callee) === 'setLoading' &&
                        arg?.type === 'ArrayExpression' &&
                        stringValue(arg.elements[0]) === data.store.loadingKey
                    ) {
                        api.todo(node, data.store.loadingMessage);
                    }
                },
            }),
        };
    },

    'no-removed-cms-helpers': (data) => {
        const RESET = 'resetCmsPageState';
        const entryOf = (name) => data.members.find((e) => e.name === name);
        const insideActions = (node) => {
            for (let cur = node.parent; cur; cur = cur.parent) {
                if (cur.type === 'Property' && propertyName(cur) === 'actions') return true;
            }
            return false;
        };
        const enclosingMethod = (node) => {
            for (let cur = node.parent; cur; cur = cur.parent) {
                if (cur.type === 'Property' && ['FunctionExpression', 'ArrowFunctionExpression'].includes(cur.value.type)) {
                    return propertyName(cur);
                }
            }
            return null;
        };
        return {
            visitors: (_context, api) => ({
                MemberExpression(node) {
                    if (thisMemberName(node) === RESET && !insideActions(node) && !api.ownsMember(node, RESET)) {
                        api.todo(node, entryOf(RESET).message);
                    }
                },
                CallExpression(node) {
                    if (node.callee.type !== 'MemberExpression' || thisMemberName(node.callee) !== '$super') return;
                    const entry = entryOf(stringValue(node.arguments[0]));
                    if (!entry) return;
                    const declarationMarked = entry.unique || entry.component.includes(api.targetAt(node));
                    if (!declarationMarked || enclosingMethod(node) !== entry.name) api.todo(node, entry.message);
                },
            }),
        };
    },

    'no-axios-cancel-token': (data) => ({
        visitors: (_context, api) => ({
            MemberExpression(node) {
                const name = propertyName(node);
                if (name === 'CancelToken') api.todo(node, data.cancelTokenMessage);
                else if (Object.hasOwn(data.internalFields, name ?? '')) api.todo(node, data.internalFieldMessage(name));
            },
            Property(node) {
                const name = propertyName(node);
                if (node.parent.type === 'ObjectPattern') {
                    if (name === 'CancelToken') api.todo(node, data.cancelTokenMessage);
                    return;
                }
                if (name === 'cancelToken') api.todo(node, data.cancelTokenMessage);
                else if (name === 'useAxiosV1' && node.value.type === 'Literal' && node.value.value === false) {
                    api.todo(node, data.useAxiosV0Message);
                }
            },
            ImportSpecifier(node) {
                if (!data.axiosSources.includes(node.parent.source.value)) return;
                const imported = node.imported.name ?? node.imported.value;
                if (imported === 'CancelToken') api.todo(node.parent, data.cancelTokenMessage);
                else if (imported === 'isCancel' || imported === 'Cancel') api.todo(node.parent, data.isCancelMessage);
            },
            CallExpression(node) {
                const callee = node.callee;
                if (
                    callee.type === 'MemberExpression' &&
                    propertyName(callee) === 'isCancel' &&
                    callee.object.type === 'Identifier' &&
                    data.axiosObjects.includes(callee.object.name)
                ) {
                    api.todo(node, data.isCancelMessage);
                }
            },
        }),
    }),

    'no-private-composition-api': (data) => {
        const privateNames = [...Object.keys(data.functions), data.overrideFunction];
        const componentPaths = ['Shopware.Component', 'Component'];
        const destructured = (declarator, api) => {
            if (declarator.id.type !== 'ObjectPattern' || !declarator.init || !componentPaths.includes(api.memberPath(declarator.init))) {
                return [];
            }
            return declarator.id.properties
                .filter((p) => p.type === 'Property' && !p.computed && p.key.type === 'Identifier' && privateNames.includes(p.key.name))
                .map((p) => ({ name: p.key.name, local: p.value.type === 'Identifier' ? p.value.name : p.key.name, node: p }));
        };
        return {
            visitors: (_context, api) => {
                let locals = new Map();
                const fnName = (node) => {
                    if (node.type === 'Identifier') return locals.get(node.name) ?? null;
                    const p = node.type === 'MemberExpression' ? api.memberPath(node) : null;
                    return privateNames.find((n) => componentPaths.some((prefix) => p === `${prefix}.${n}`)) ?? null;
                };
                return {
                    Program(program) {
                        locals = new Map();
                        walk(program, (n) => {
                            if (n.type === 'VariableDeclarator') destructured(n, api).forEach(({ name, local }) => locals.set(local, name));
                        });
                    },
                    VariableDeclarator(node) {
                        for (const { name, node: prop } of destructured(node, api)) {
                            api.todo(prop, name === data.overrideFunction ? data.overrideMessage(null) : data.functions[name]);
                        }
                    },
                    CallExpression(node) {
                        const name = fnName(node.callee);
                        if (name === data.overrideFunction) {
                            const curried = node.parent.type === 'CallExpression' && node.parent.callee === node ? node.parent : null;
                            api.todo(node, data.overrideMessage(stringValue(curried?.arguments[0])));
                        } else if (name && node.callee.type === 'Identifier') {
                            api.todo(node, data.functions[name]);
                        }
                    },
                    MemberExpression(node) {
                        const isCallee = node.parent.type === 'CallExpression' && node.parent.callee === node;
                        if (!isCallee && fnName(node) === data.overrideFunction) api.todo(node, data.overrideMessage(null));
                    },
                };
            },
        };
    },

    'no-flag-gated-behaviour': (data) => {
        const chainNames = (node) => {
            if (node.type === 'Identifier') return [node.name];
            if (node.type === 'ChainExpression') return chainNames(node.expression);
            if (node.type !== 'MemberExpression') return [];
            const prop = !node.computed && node.property.type === 'Identifier' ? [node.property.name] : [];
            return [...chainNames(node.object), ...prop];
        };
        return {
            visitors: (context, api) => ({
                Program() {
                    for (const override of findOverrides(context)) {
                        if (!override.options) continue;
                        for (const member of declaredMembers(override.options)) {
                            const entry = data.declarations.find(
                                (c) => c.component === override.target && c.name === member.name && c.kinds.includes(member.kind),
                            );
                            if (entry) api.todo(member.node, entry.message);
                        }
                    }
                },
                CallExpression(node) {
                    const callee = node.callee.type === 'MemberExpression' && !node.callee.computed ? node.callee.property : node.callee;
                    if (callee.type === 'Identifier' && callee.name === 'encodeURI') {
                        const names = node.arguments[0] ? chainNames(node.arguments[0]) : [];
                        if (names.at(-1) === 'url' && names.slice(0, -1).some((n) => /thumbnail/i.test(n))) {
                            api.todo(node, data.encodeThumbnailUrl.message);
                        }
                    }
                    const call = api.serviceCall(node);
                    const { service, method, templateDataIndex, message } = data.sendMailTemplate;
                    if (call?.service === service && call.method === method && !node.arguments.some((a) => a.type === 'SpreadElement')) {
                        const arg = node.arguments[templateDataIndex];
                        if (!arg || (arg.type === 'Literal' && arg.value === null) || (arg.type === 'Identifier' && arg.name === 'undefined')) {
                            api.todo(node, message);
                        }
                    }
                },
            }),
        };
    },

    'no-vite-8-pitfalls': (data) => ({
        visitors: (context, api) => {
            const filename = context.physicalFilename ?? context.filename ?? '';
            return {
                Program(program) {
                    if (!data.configFile.test(path.basename(filename))) return;
                    const first = [...program.body, ...context.sourceCode.getAllComments()]
                        .filter((n) => !String(n.value ?? '').includes(`${TODO_PREFIX}(`))
                        .sort((a, b) => a.range[0] - b.range[0])[0];
                    if (first) api.todo(first, data.configMessage);
                },
                ImportDeclaration(node) {
                    const hasDefault = node.specifiers.some((s) => s.type === 'ImportDefaultSpecifier');
                    if (node.importKind === 'type' || !hasDefault || typeof node.source.value !== 'string') return;
                    if (importsCommonJs(node.source.value, path.dirname(filename), data)) api.todo(node, data.commonJsMessage);
                },
            };
        },
    }),

    'no-vuex-state': (data) => ({
        visitors: (_context, api) => {
            const vuexRoot = (node) => {
                const p = api.memberPath(node);
                if (p === 'Shopware.State' || p === 'this.$store') return p;
                if (node.type === 'MemberExpression' && propertyName(node) === 'state' && isFactoryContainer(node.object)) {
                    return "Shopware.Application.getContainer('factory').state";
                }
                return null;
            };
            return {
                MemberExpression(node) {
                    const objectRoot = vuexRoot(node.object);
                    if (objectRoot) {
                        api.todo(node, data.stateMessage(objectRoot, vuexShape(node)));
                        return;
                    }
                    const root = vuexRoot(node);
                    if (root && !isObjectOf(node.parent, node)) api.todo(node, data.stateMessage(root, { kind: 'other' }));
                },
                VariableDeclarator(node) {
                    if (node.id.type !== 'ObjectPattern' || node.init?.type !== 'Identifier' || node.init.name !== 'Shopware') return;
                    for (const prop of node.id.properties) {
                        if (prop.type === 'Property' && !prop.computed && prop.key.name === 'State') {
                            api.todo(prop, data.stateMessage('Shopware.State', { kind: 'other' }));
                        }
                    }
                },
                CallExpression(node) {
                    const callee = node.callee.type === 'Identifier' ? node.callee.name : propertyName(node.callee);
                    if (Object.hasOwn(data.mapHelpers, callee ?? '')) {
                        api.todo(node, data.mapHelperMessage(callee, stringValue(node.arguments[0])));
                    }
                },
                'ObjectPattern > Property'(node) {
                    const name = !node.computed && node.key.type === 'Identifier' ? node.key.name : null;
                    if (Object.hasOwn(data.mapHelpers, name ?? '')) api.todo(node, data.mapHelperMessage(name, null));
                },
                TSInterfaceDeclaration(node) {
                    if (node.id.name === 'VuexRootState') api.todo(node, data.rootStateMessage);
                },
            };
        },
        templateVisitors: (context, api) => ({
            VText(node) {
                const text = context.sourceCode.text.slice(node.range[0], node.range[1]);
                for (const match of text.matchAll(/\{\{[^}]*?(?<![\w$.])(\$store\b[\w$.[\]'"/-]*)/g)) {
                    const offset = node.range[0] + match.index + match[0].length - match[1].length;
                    const [, stateModule, stateRest] = /^\$store\.state\.([\w$]+)(\.[\w$]+)?/.exec(match[1]) ?? [];
                    const [, getter] = /^\$store\.getters\[['"]([^'"]+)['"]\]/.exec(match[1]) ?? [];
                    const shape = stateModule
                        ? { kind: 'get', module: stateModule, rest: stateRest ?? '' }
                        : getter
                          ? { kind: 'getter', ...splitVuexPath(getter) }
                          : { kind: 'other' };
                    api.todo({ range: [offset, offset + match[1].length] }, data.stateMessage('$store', shape), 'template');
                }
            },
            Identifier(node) {
                const parent = node.parent;
                if (node.name !== '$store' || (parent.type === 'MemberExpression' && parent.property === node && !parent.computed)) return;
                api.todo(node, data.stateMessage('$store', isObjectOf(parent, node) ? vuexShape(parent) : { kind: 'other' }), 'template');
            },
        }),
    }),

    'no-product-states': (data) => {
        const unique = new Map(data.members.filter((e) => e.unique).map((e) => [e.name, e.message]));
        const stateValues = new Map(data.stateValues.map((e) => [e.value, e.message]));
        const lastName = (node) => {
            if (node.type === 'Identifier') return node.name;
            if (node.type === 'ThisExpression') return 'this';
            if (node.type === 'ChainExpression') return lastName(node.expression);
            if (node.type === 'MemberExpression' && !node.computed && node.property.type === 'Identifier') return node.property.name;
            return null;
        };
        const isOwnStoreState = (node) => {
            const stateObj = node.parent;
            for (let cur = stateObj?.parent; cur; cur = cur.parent) {
                if (cur.type !== 'Property') continue;
                const def = cur.parent;
                const idProp = def.properties.find((p) => propertyName(p) === 'id');
                const storeId = idProp ? stringValue(idProp.value) : null;
                return (
                    propertyName(cur) === 'state' &&
                    returnedObject(cur.value) === stateObj &&
                    def.parent?.type === 'CallExpression' &&
                    storeId !== null &&
                    storeId !== 'swProductDetail'
                );
            }
            return false;
        };
        const forScope = (scope) => (context, api) => {
            const flaggedLines = new Set();
            const record = (node) => flaggedLines.add(node.loc.start.line);
            const report = (node, message) => {
                record(node);
                api.todo(node, message, scope);
            };
            const { objects, targetPrefix, exclude, message: statesMsg } = data.statesProperty;
            const visitors = {
                MemberExpression(node) {
                    if (node.computed || node.property.type !== 'Identifier') return;
                    const name = node.property.name;
                    if (unique.has(name)) {
                        if (node.object.type === 'ThisExpression') {
                            if (!api.ownsMember(node, name)) record(node);
                        } else {
                            report(node, unique.get(name));
                        }
                        return;
                    }
                    if (name === 'states') {
                        const objName = lastName(node.object);
                        const targets = scope === 'script' ? [api.targetAt(node)] : targetsOfTemplate(context);
                        if (
                            (objName && objects.test(objName)) ||
                            (targets.some((t) => t?.startsWith(targetPrefix)) && !(objName && exclude.test(objName)))
                        ) {
                            report(node, statesMsg);
                        }
                    }
                },
                Property(node) {
                    const name = propertyName(node);
                    if (unique.has(name) && !api.isOwnDeclaration(node) && !isOwnStoreState(node)) report(node, unique.get(name));
                },
                Literal(node) {
                    const msg = typeof node.value === 'string' ? stateValues.get(node.value) : undefined;
                    if (msg && !flaggedLines.has(node.loc.start.line)) report(node, msg);
                },
            };
            if (scope === 'template') {
                visitors.Identifier = (node) => {
                    if (unique.has(node.name)) record(node);
                };
                visitors.VAttribute = (node) => {
                    const name = attributeName(node);
                    const msg = name ? unique.get(toCamel(name)) : undefined;
                    if (msg) report(node, msg);
                };
            }
            return visitors;
        };
        return { visitors: forScope('script'), templateVisitors: forScope('template') };
    },
};

module.exports = Object.fromEntries(
    Object.entries(DATA).map(([ruleName, data]) => [
        ruleName,
        createTodoRule({ ...data, ...(CUSTOM_HOOKS[ruleName]?.(data) ?? {}) }),
    ]),
);
