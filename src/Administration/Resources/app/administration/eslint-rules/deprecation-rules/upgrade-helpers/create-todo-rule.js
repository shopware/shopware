/**
 * @sw-package framework
 *
 * Builds an upgrade codemod that only writes TODO comments, from a data table with `id` (registry id, part of the
 * TODO tag), `description` and any of these matchers, each entry with a `message`:
 *
 * - `components: { name: message }`: template tags and `Component.override/extend/build` calls with that name or base.
 * - `members: [{ component, name, unique?, kinds? }]`: declared option keys and `this.<name>` in overrides and
 *   extensions of `component` (a name or a list), and free identifiers in templates that override it, `{{ … }}` of
 *   `.html.twig` included. `unique: true` matches the name anywhere, `kinds` limits the declared keys to option
 *   kinds like `['methods']`. References have no kind and always match, so list only names that the component
 *   no longer has in 6.8, also not through a mixin. A name the override declares in `data` itself is its own
 *   state: neither the script declarations nor `this.<name>` of that override are marked, unless `kinds` lists
 *   `data`. The same goes for every name in `data`, `computed`, `methods` or `props` of a component the extension
 *   registers itself (`Component.register`, or `export default` outside a core component folder).
 * - `calls: [{ service, method }]`: `this.<service>.<method>()`, `Shopware.Service('<service>').<method>()` and
 *   `<service>.<method>()`.
 * - `globals: [{ path }]`: member chains that start with `path`, also through `const { X } = Shopware`.
 * - `literals: [{ value }]`, `imports: [{ source }]`: string and template literals, where `${…}` reads as `*`, also
 *   in templates (expressions, static attribute values and `{{ … }}` of `.html.twig`), and import sources (string or
 *   RegExp).
 * - `events: [{ component, name }]`: `@<name>` on the component's tag and `$emit('<name>')` in its overrides.
 * - `visitors`, `templateVisitors`: extra visitors that get `api.todo(node, message, scope)`, and
 *   `api.ownsMember(node, name)` / `api.isOwnDeclaration(node)` for the own members above.
 */

const { reportTodo, isTwigFile } = require('./todo-comment');
const { readComponentCall, elementName, stringValue, walk } = require('./component-tags');
const { findOverrides, findOwnComponents, targetAt } = require('./override-target');
const { declaredMembers, thisMemberName, destructuredThisMembers, templateMemberReferences } = require('./member-usage');
const { shopwareAliases, memberPath, serviceCall } = require('./global-calls');
const { targetsOfTemplate } = require('./twig-target');
const { twigInterpolations } = require('./twig-interpolations');

const asList = (value) => (Array.isArray(value) ? value : [value]);
const CORE_COMPONENT_NAME = /^sw-[a-z0-9-]+$/;
// The kinds that declare `this.<name>` of a component the extension registers itself. `inject` reads what a core
// component provides, `watch`, `emits` and `provide` declare no member of the component.
const OWN_KINDS = [
    'data',
    'computed',
    'methods',
    'props',
];
const contains = (outer, node) => outer.range[0] <= node.range[0] && node.range[1] <= outer.range[1];

/**
 * The names and declaring nodes of the members of `kinds` that a component options object declares.
 */
function ownMembersOf(options, kinds) {
    const members = declaredMembers(options).filter((member) => kinds.includes(member.kind));

    return {
        options,
        names: new Set(members.map((member) => member.name)),
        nodes: new Set(members.map((member) => member.node)),
    };
}

function matches(pattern, value) {
    return pattern instanceof RegExp ? pattern.test(value) : pattern === value;
}

/**
 * Where a template TODO goes: above the element for an expression in an attribute (a comment may not sit inside
 * a start tag), above the expression for interpolations in text.
 */
function templateAnchor(node) {
    for (let current = node; current; current = current.parent) {
        if (current.type === 'VStartTag') {
            return current.parent;
        }

        if (current.type === 'VExpressionContainer' && current.parent?.type === 'VElement') {
            return current;
        }
    }

    return node;
}

function mergeVisitors(...visitorSets) {
    const merged = {};

    for (const visitors of visitorSets) {
        for (const [key, handler] of Object.entries(visitors ?? {})) {
            const previous = merged[key];

            merged[key] = previous
                ? (...args) => {
                      previous(...args);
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
    const literalEntry = (text) => literals.find((candidate) => matches(candidate.value, text));

    /**
     * A unique name matches anywhere, except in an override of another core component that declares it itself:
     * there it belongs to that component.
     */
    function memberEntry(targets, name, kind, declared = false) {
        return members.find((entry) => {
            if (entry.name !== name || (kind && entry.kinds && !entry.kinds.includes(kind))) {
                return false;
            }

            const owners = entry.component ? asList(entry.component) : [];

            if (targets.some((target) => owners.includes(target))) {
                return true;
            }

            if (!entry.unique) {
                return false;
            }

            return !declared || owners.length === 0 || !targets.some((target) => CORE_COMPONENT_NAME.test(target));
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
            const ownDefinitions = () => {
                definitions ??= [
                    ...findOverrides(context)
                        .filter(({ options }) => options)
                        .map(({ options }) => ownMembersOf(options, ['data'])),
                    ...findOwnComponents(context).map((options) => ownMembersOf(options, OWN_KINDS)),
                ];

                return definitions;
            };
            const ownsMember = (node, name) =>
                ownDefinitions().some(({ options, names }) => contains(options, node) && names.has(name));
            const isOwnDeclaration = (node) => ownDefinitions().some(({ nodes }) => nodes.has(node));
            // Own members keep working in 6.8, unless the entry lists `data` in `kinds`.
            const memberTodo = (node, name, entry) => {
                if (entry && (entry.kinds?.includes('data') || !ownsMember(node, name))) {
                    todo(node, entry.message);
                }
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
                    const entry = typeof node.value === 'string' && node.parent?.type !== 'ImportDeclaration' && literalEntry(node.value);

                    if (entry) {
                        todo(node, entry.message, scope);
                    }
                },
                TemplateLiteral(node) {
                    const entry = literalEntry(node.quasis.map((quasi) => quasi.value.cooked).join('*'));

                    if (entry) {
                        todo(node, entry.message, scope);
                    }
                },
            });

            const scriptVisitors = {
                Program(node) {
                    aliases = shopwareAliases(node);

                    if (members.length === 0) {
                        return;
                    }

                    for (const override of findOverrides(context)) {
                        if (!override.options) {
                            continue;
                        }

                        for (const member of declaredMembers(override.options)) {
                            memberTodo(member.node, member.name, memberEntry([override.target], member.name, member.kind, true));
                        }
                    }
                },
                CallExpression(node) {
                    const call = readComponentCall(node);

                    if (call) {
                        const name = call.method === 'extend' ? call.target : call.name;

                        if (name && components.has(name)) {
                            todo(node, components.get(name));
                        }
                    }

                    if (calls.length > 0) {
                        const found = serviceCall(node, aliases);
                        const entry = found && calls.find((candidate) => candidate.service === found.service && candidate.method === found.method);

                        if (entry) {
                            todo(node, entry.message);
                        }
                    }

                    if (events.length > 0 && node.callee.type === 'MemberExpression' && thisMemberName(node.callee) === '$emit') {
                        const eventName = stringValue(node.arguments[0]);
                        const target = targetAt(context, node);
                        const entry = events.find(
                            (candidate) => candidate.name === eventName && (!candidate.component || asList(candidate.component).includes(target)),
                        );

                        if (entry) {
                            todo(node, entry.message);
                        }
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
                        const entry = resolved && globals.find((candidate) => resolved === candidate.path || resolved.startsWith(`${candidate.path}.`));

                        if (entry) {
                            todo(node, entry.message);
                        }
                    }
                },
                VariableDeclarator(node) {
                    if (members.length === 0) {
                        return;
                    }

                    for (const member of destructuredThisMembers(node)) {
                        const target = targetAt(context, node);

                        memberTodo(member.node, member.name, memberEntry(target ? [target] : [], member.name));
                    }
                },
                ...literalVisitors('script'),
                ImportDeclaration(node) {
                    const entry = imports.find((candidate) => matches(candidate.source, node.source.value));

                    if (entry) {
                        todo(node, entry.message);
                    }
                },
            };

            const parserServices = context.sourceCode.parserServices;

            if (!parserServices?.defineTemplateBodyVisitor) {
                return mergeVisitors(scriptVisitors, spec.visitors?.(context, api));
            }

            let templateTargets = null;
            const targetsOfFile = () => {
                templateTargets ??= targetsOfTemplate(context);

                return templateTargets;
            };

            const templateLiterals = literalVisitors('template');
            const templateVisitors = {
                ...templateLiterals,
                // Static attribute values like `to="sw.…"`.
                VLiteral(node) {
                    const entry = node.parent.type === 'VAttribute' && !node.parent.directive && literalEntry(node.value);

                    if (entry) {
                        todo(node, entry.message, 'template');
                    }
                },
                VElement(node) {
                    const message = components.get(elementName(node));

                    if (message) {
                        todo(node, message, 'template');
                    }

                    if (events.length === 0) {
                        return;
                    }

                    for (const attribute of node.startTag.attributes) {
                        if (!attribute.directive || attribute.key.name?.name !== 'on' || attribute.key.argument?.type !== 'VIdentifier') {
                            continue;
                        }

                        const eventName = attribute.key.argument.rawName ?? attribute.key.argument.name;
                        const entry = events.find(
                            (candidate) => candidate.name === eventName && (!candidate.component || asList(candidate.component).includes(elementName(node))),
                        );

                        if (entry) {
                            todo(node, entry.message, 'template');
                        }
                    }
                },
                VExpressionContainer(node) {
                    if (members.length === 0) {
                        return;
                    }

                    for (const identifier of templateMemberReferences(node)) {
                        const entry = memberEntry(targetsOfFile(), identifier.name);

                        if (entry) {
                            todo(identifier, entry.message, 'template');
                        }
                    }
                },
                // In `.html.twig` files the parser keeps `{{ … }}` as text, so interpolations are read separately.
                VText(node) {
                    if ((members.length === 0 && literals.length === 0) || !isTwigFile(context)) {
                        return;
                    }

                    for (const { expression, references } of twigInterpolations(context.sourceCode, node)) {
                        for (const identifier of references) {
                            const entry = memberEntry(targetsOfFile(), identifier.name);

                            if (entry) {
                                todo(identifier, entry.message, 'template');
                            }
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

module.exports = {
    createTodoRule,
    mergeVisitors,
    templateAnchor,
};
