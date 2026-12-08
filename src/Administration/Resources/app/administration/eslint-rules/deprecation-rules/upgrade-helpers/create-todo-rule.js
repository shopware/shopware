/**
 * @sw-package framework
 *
 * Factory for comment-only upgrade codemods that insert `TODO Codemod(6.8, <id>): …` markers.
 */

const {
    reportTodo,
    isTwigFile,
    readComponentCall,
    elementName,
    stringValue,
    walk,
    findOverrides,
    findOwnComponents,
    targetAt,
    declaredMembers,
    thisMemberName,
    destructuredThisMembers,
    templateMemberReferences,
    shopwareAliases,
    memberPath,
    serviceCall,
    targetsOfTemplate,
    twigInterpolations,
} = require('./helpers');

const asList = (value) => (Array.isArray(value) ? value : [value]);
const CORE_COMPONENT_NAME = /^sw-[a-z0-9-]+$/;
const OWN_KINDS = ['data', 'computed', 'methods', 'props'];
const contains = (outer, node) => outer.range[0] <= node.range[0] && node.range[1] <= outer.range[1];
const matches = (pattern, value) => (pattern instanceof RegExp ? pattern.test(value) : pattern === value);

function ownMembersOf(options, kinds) {
    const members = declaredMembers(options).filter((m) => kinds.includes(m.kind));
    return { options, names: new Set(members.map((m) => m.name)), nodes: new Set(members.map((m) => m.node)) };
}

function templateAnchor(node) {
    for (let current = node; current; current = current.parent) {
        if (current.type === 'VStartTag') return current.parent;
        if (current.type === 'VExpressionContainer' && current.parent?.type === 'VElement') return current;
    }
    return node;
}

function mergeVisitors(...visitorSets) {
    const merged = {};
    for (const visitors of visitorSets) {
        for (const [key, handler] of Object.entries(visitors ?? {})) {
            const prev = merged[key];
            merged[key] = prev
                ? (...args) => {
                      prev(...args);
                      handler(...args);
                  }
                : handler;
        }
    }
    return merged;
}

function createTodoRule(spec) {
    const components = new Map(Object.entries(spec.components ?? {}));
    const members = spec.members ?? [];
    const calls = spec.calls ?? [];
    const globals = spec.globals ?? [];
    const literals = spec.literals ?? [];
    const imports = spec.imports ?? [];
    const events = spec.events ?? [];
    const literalEntry = (text) => literals.find((c) => matches(c.value, text));

    function memberEntry(targets, name, kind, declared = false) {
        return members.find((entry) => {
            if (entry.name !== name || (kind && entry.kinds && !entry.kinds.includes(kind))) return false;
            const owners = entry.component ? asList(entry.component) : [];
            if (targets.some((t) => owners.includes(t))) return true;
            if (!entry.unique) return false;
            return !declared || owners.length === 0 || !targets.some((t) => CORE_COMPONENT_NAME.test(t));
        });
    }

    return {
        meta: {
            type: 'problem',
            fixable: 'code',
            docs: { description: spec.description ?? `Marks spots of the ${spec.id} upgrade with a TODO comment.` },
            schema: [],
        },
        create(context) {
            const seen = new Set();
            const todo = (node, message, scope = 'script') =>
                reportTodo(context, {
                    id: spec.id,
                    message,
                    range: (scope === 'template' ? templateAnchor(node) : node).range,
                    scope,
                    seen,
                });

            let aliases = new Map();
            let definitions = null;
            const ownDefinitions = () =>
                (definitions ??= [
                    ...findOverrides(context)
                        .filter(({ options }) => options)
                        .map(({ options }) => ownMembersOf(options, ['data'])),
                    ...findOwnComponents(context).map((options) => ownMembersOf(options, OWN_KINDS)),
                ]);
            const ownsMember = (node, name) =>
                ownDefinitions().some(({ options, names }) => contains(options, node) && names.has(name));
            const isOwnDeclaration = (node) => ownDefinitions().some(({ nodes }) => nodes.has(node));
            const memberTodo = (node, name, entry) => {
                if (entry && (entry.kinds?.includes('data') || !ownsMember(node, name))) todo(node, entry.message);
            };

            const api = {
                todo,
                aliases: () => aliases,
                memberPath: (node) => memberPath(node, aliases),
                serviceCall: (node) => serviceCall(node, aliases),
                targetAt: (node) => targetAt(context, node),
                ownsMember,
                isOwnDeclaration,
            };

            const literalVisitors = (scope) => ({
                Literal(node) {
                    const entry =
                        typeof node.value === 'string' && node.parent?.type !== 'ImportDeclaration' && literalEntry(node.value);
                    if (entry) todo(node, entry.message, scope);
                },
                TemplateLiteral(node) {
                    const entry = literalEntry(node.quasis.map((q) => q.value.cooked).join('*'));
                    if (entry) todo(node, entry.message, scope);
                },
            });

            const scriptVisitors = {
                Program(node) {
                    aliases = shopwareAliases(node);
                    if (members.length === 0) return;
                    for (const override of findOverrides(context)) {
                        if (!override.options) continue;
                        for (const m of declaredMembers(override.options)) {
                            memberTodo(m.node, m.name, memberEntry([override.target], m.name, m.kind, true));
                        }
                    }
                },
                CallExpression(node) {
                    const call = readComponentCall(node);
                    if (call) {
                        const name = call.method === 'extend' ? call.target : call.name;
                        if (name && components.has(name)) todo(node, components.get(name));
                    }
                    if (calls.length > 0) {
                        const found = serviceCall(node, aliases);
                        const entry = found && calls.find((c) => c.service === found.service && c.method === found.method);
                        if (entry) todo(node, entry.message);
                    }
                    if (events.length > 0 && node.callee.type === 'MemberExpression' && thisMemberName(node.callee) === '$emit') {
                        const eventName = stringValue(node.arguments[0]);
                        const target = targetAt(context, node);
                        const entry = events.find(
                            (c) => c.name === eventName && (!c.component || asList(c.component).includes(target)),
                        );
                        if (entry) todo(node, entry.message);
                    }
                },
                MemberExpression(node) {
                    const name = thisMemberName(node);
                    if (name && members.length > 0) {
                        const target = targetAt(context, node);
                        memberTodo(node, name, memberEntry(target ? [target] : [], name));
                    }
                    if (globals.length > 0 && !(node.parent.type === 'MemberExpression' && node.parent.object === node)) {
                        const resolved = memberPath(node, aliases);
                        const entry =
                            resolved && globals.find((c) => resolved === c.path || resolved.startsWith(`${c.path}.`));
                        if (entry) todo(node, entry.message);
                    }
                },
                VariableDeclarator(node) {
                    if (members.length === 0) return;
                    for (const m of destructuredThisMembers(node)) {
                        const target = targetAt(context, node);
                        memberTodo(m.node, m.name, memberEntry(target ? [target] : [], m.name));
                    }
                },
                ...literalVisitors('script'),
                ImportDeclaration(node) {
                    const entry = imports.find((c) => matches(c.source, node.source.value));
                    if (entry) todo(node, entry.message);
                },
            };

            const parserServices = context.sourceCode.parserServices;
            if (!parserServices?.defineTemplateBodyVisitor) {
                return mergeVisitors(scriptVisitors, spec.visitors?.(context, api));
            }

            let templateTargets = null;
            const targetsOfFile = () => (templateTargets ??= targetsOfTemplate(context));
            const templateLiterals = literalVisitors('template');
            const templateVisitors = {
                ...templateLiterals,
                VLiteral(node) {
                    const entry = node.parent.type === 'VAttribute' && !node.parent.directive && literalEntry(node.value);
                    if (entry) todo(node, entry.message, 'template');
                },
                VElement(node) {
                    const message = components.get(elementName(node));
                    if (message) todo(node, message, 'template');
                    if (events.length === 0) return;

                    for (const attr of node.startTag.attributes) {
                        if (!attr.directive || attr.key.name?.name !== 'on' || attr.key.argument?.type !== 'VIdentifier') {
                            continue;
                        }
                        const eventName = attr.key.argument.rawName ?? attr.key.argument.name;
                        const entry = events.find(
                            (c) => c.name === eventName && (!c.component || asList(c.component).includes(elementName(node))),
                        );
                        if (entry) todo(node, entry.message, 'template');
                    }
                },
                VExpressionContainer(node) {
                    if (members.length === 0) return;
                    for (const id of templateMemberReferences(node)) {
                        const entry = memberEntry(targetsOfFile(), id.name);
                        if (entry) todo(id, entry.message, 'template');
                    }
                },
                VText(node) {
                    if ((members.length === 0 && literals.length === 0) || !isTwigFile(context)) return;
                    for (const { expression, references } of twigInterpolations(context.sourceCode, node)) {
                        for (const id of references) {
                            const entry = memberEntry(targetsOfFile(), id.name);
                            if (entry) todo(id, entry.message, 'template');
                        }
                        walk(expression, (child) => templateLiterals[child.type]?.(child));
                    }
                },
            };

            return parserServices.defineTemplateBodyVisitor(
                mergeVisitors(templateVisitors, spec.templateVisitors?.(context, api)),
                mergeVisitors(scriptVisitors, spec.visitors?.(context, api)),
            );
        },
    };
}

module.exports = { createTodoRule, templateAnchor };
