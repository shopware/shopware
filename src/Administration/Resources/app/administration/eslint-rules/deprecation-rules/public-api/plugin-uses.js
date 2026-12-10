/**
 * @sw-package framework
 *
 * Finds what a plugin file uses of the Administration, with the upgrade helpers: the components it overrides or
 * extends, the members it declares, calls through `$super` or reads through `this` and in templates, the blocks
 * it overrides, and the strings that can be a snippet key, a position identifier or a data set id. It does not
 * judge a use; the rules that look the uses up do.
 *
 * A use is `{ kind, units, name, loc, via }`:
 * - `kind`: `component`, `member`, `block` or `literal`
 * - `units`: the components the use is about, empty when the file does not say which
 * - `via`: how the use was found, `target`, `declared`, `super`, `this`, `template` or `literal`
 * - `memberKinds`: for a member, the kinds of member the use can mean, all when absent
 * - `callsSuper`: for a declared `computed` or `methods` entry, whether the override calls `$super('<name>')`
 * - `content`: for a block, the text of the override, which a change about one scope variable needs
 * - `nested`: for a block, whether it stands inside another block of the file. Such a block does not override
 *   anything by itself, so a name the core lacks is the plugin's own block.
 * - `templateBlocks`: for a block, the names of every block of the file, nested ones included
 *
 * A name that an override declares itself in `data`, `props`, `computed`, `methods` or `inject`, a member of a
 * component the file registers itself and every use in a spec file belong to the plugin. Reading or watching them
 * is no use; declaring one that the component has is.
 */

const { walk } = require('../upgrade-helpers/component-tags');
const { mergeVisitors } = require('../upgrade-helpers/create-todo-rule');
const {
    declaredMembers,
    destructuredThisMembers,
    templateMemberReferences,
    thisMemberName,
} = require('../upgrade-helpers/member-usage');
const { findOverrides, findOwnComponents, targetsAt } = require('../upgrade-helpers/override-target');
const { defineKeyVisitors } = require('../upgrade-helpers/string-literals');
const { isTwigFile } = require('../upgrade-helpers/todo-comment');
const { blocksWithContent } = require('../upgrade-helpers/twig-block-overrides');
const { locOf, twigInterpolations } = require('../upgrade-helpers/twig-interpolations');
const { targetsOfTemplate, templateOwner } = require('../upgrade-helpers/twig-target');

const SPEC_FILE = /\.spec\.[cm]?[jt]s$/;

/** The kinds of member a key of an options object can override. */
const DECLARED_KINDS = {
    computed: ['computed'],
    methods: ['method'],
    props: ['prop'],
    inject: ['inject'],
    provide: ['provide'],
    emits: ['emit'],
    watch: ['data', 'computed', 'prop'],
};

const OWN_KINDS = ['data', 'computed', 'methods', 'props', 'inject'];

function contains(outer, node) {
    return outer.range[0] <= node.range[0] && node.range[1] <= outer.range[1];
}

/** The member `$super('<name>')` calls, also for the getter or setter of a computed, `$super('<name>.get')`. */
function superCallName(node) {
    if (node.type !== 'CallExpression' || node.callee.type !== 'MemberExpression') {
        return null;
    }

    const [first] = node.arguments;

    return thisMemberName(node.callee) === '$super' && first?.type === 'Literal' && typeof first.value === 'string'
        ? first.value.replace(/\.(?:get|set)$/, '')
        : null;
}

function superCalls(options) {
    const names = new Set();

    walk(options, (node) => {
        const name = superCallName(node);

        if (name !== null) {
            names.add(name);
        }
    });

    return names;
}

function ownNamesOf(options) {
    return new Set(
        declaredMembers(options)
            .filter(({ kind }) => OWN_KINDS.includes(kind))
            .map(({ name }) => name),
    );
}

/**
 * The names that belong to the plugin, of overrides and of the components the file registers itself, each with
 * the options object it applies in.
 */
function ownNames(context) {
    return [
        ...findOverrides(context)
            .map(({ options }) => options)
            .filter(Boolean),
        ...findOwnComponents(context),
    ].map((options) => ({ options, names: ownNamesOf(options) }));
}

/** The options objects of the overrides in the file, each with the components it overrides. */
function overriddenOptions(context) {
    const byOptions = new Map();

    findOverrides(context)
        .filter(({ options }) => options)
        .forEach(({ target, options }) => byOptions.set(options, [...(byOptions.get(options) ?? []), target]));

    return [...byOptions].map(([options, targets]) => ({ options, targets }));
}

/** A watcher of a name the override declares itself watches the plugin's own member. */
function isDeclaredUse({ kind, name }, own) {
    return kind !== 'data' && !(kind === 'watch' && own.has(name));
}

function scriptUses(context, emit) {
    let owned = null;
    const ownsMember = (node, name) => {
        owned ??= ownNames(context);

        return owned.some(({ options, names }) => contains(options, node) && names.has(name));
    };
    const memberOfThis = (node, name, use) => {
        const targets = targetsAt(context, node);

        if (targets.length > 0 && !ownsMember(node, name)) {
            emit({ kind: 'member', units: targets, name, loc: use.loc, via: 'this' });
        }
    };

    return {
        Program() {
            findOverrides(context).forEach(({ target, node }) => {
                emit({ kind: 'component', units: [target], name: target, loc: node.loc, via: 'target' });
            });

            overriddenOptions(context).forEach(({ options, targets }) => {
                const calledSuper = superCalls(options);
                const own = ownNamesOf(options);

                declaredMembers(options)
                    .filter((member) => isDeclaredUse(member, own))
                    .forEach((member) => {
                        emit({
                            kind: 'member',
                            units: targets,
                            name: member.name,
                            loc: member.node.loc,
                            via: 'declared',
                            memberKinds: DECLARED_KINDS[member.kind],
                            ...(member.kind === 'computed' || member.kind === 'methods'
                                ? { callsSuper: calledSuper.has(member.name) }
                                : {}),
                        });
                    });
            });
        },
        CallExpression(node) {
            const name = superCallName(node);
            const targets = name === null ? [] : targetsAt(context, node);

            if (targets.length > 0) {
                emit({
                    kind: 'member',
                    units: targets,
                    name,
                    loc: node.arguments[0].loc,
                    via: 'super',
                    memberKinds: ['method', 'computed'],
                });
            }
        },
        MemberExpression(node) {
            const name = thisMemberName(node);

            if (name !== null) {
                memberOfThis(node, name, node);
            }
        },
        VariableDeclarator(node) {
            destructuredThisMembers(node).forEach((member) => memberOfThis(node, member.name, member.node));
        },
    };
}

function blockUses(context, emit) {
    const owner = templateOwner(context);

    if (owner.ownComponent) {
        return;
    }

    const { sourceCode } = context;
    const blocks = blocksWithContent(sourceCode.text);
    const templateBlocks = blocks.map(({ name }) => name);

    blocks.forEach(({ name, range, content, nested }) => {
        emit({
            kind: 'block',
            units: owner.targets,
            name,
            loc: locOf(sourceCode, { range }),
            via: 'target',
            content,
            nested,
            templateBlocks,
        });
    });
}

function templateUses(context, emit) {
    const { sourceCode } = context;
    let targets = null;
    const targetsOfFile = () => {
        targets ??= isTwigFile(context) && templateOwner(context).ownComponent ? [] : targetsOfTemplate(context);

        return targets;
    };
    const emitReferences = (identifiers) => {
        if (targetsOfFile().length === 0) {
            return;
        }

        identifiers.forEach((identifier) =>
            emit({
                kind: 'member',
                units: targetsOfFile(),
                name: identifier.name,
                loc: locOf(sourceCode, identifier),
                via: 'template',
            }),
        );
    };

    return {
        VExpressionContainer(node) {
            emitReferences(templateMemberReferences(node));
        },
        VText(node) {
            if (isTwigFile(context)) {
                twigInterpolations(sourceCode, node).forEach(({ references }) => emitReferences(references));
            }
        },
    };
}

/**
 * The ESLint visitors that call `onUse(use)` for every use of the linted file.
 */
function definePluginUses(context, onUse) {
    const filename = context.physicalFilename ?? context.filename ?? '';

    if (SPEC_FILE.test(filename)) {
        return {};
    }

    const seen = new Set();
    const emit = (use) => {
        const key = `${use.kind}:${use.name}:${use.loc.start.line}:${use.loc.start.column}:${use.via}`;

        if (!seen.has(key)) {
            seen.add(key);
            onUse(use);
        }
    };
    const literal = (node, value, scope) => {
        const loc = scope === 'template' ? locOf(context.sourceCode, node) : node.loc;

        emit({ kind: 'literal', units: [], name: value, loc, via: 'literal' });
    };
    const scriptVisitors = isTwigFile(context)
        ? { Program: () => blockUses(context, emit) }
        : scriptUses(context, emit);
    const stringVisitors = defineKeyVisitors(context, literal);
    const parserServices = context.sourceCode.parserServices;

    if (!parserServices?.defineTemplateBodyVisitor) {
        return mergeVisitors(scriptVisitors, stringVisitors);
    }

    return mergeVisitors(
        stringVisitors,
        parserServices.defineTemplateBodyVisitor(templateUses(context, emit), scriptVisitors),
    );
}

module.exports = {
    definePluginUses,
};
