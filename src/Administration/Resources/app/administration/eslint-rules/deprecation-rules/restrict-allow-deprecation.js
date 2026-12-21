/**
 * @sw-package framework
 *
 * `allowDeprecation()` lets a spec pass while the code it tests reports a deprecation, and it matches any message
 * that contains its text. So it stays in the spec of the deprecated code: every message of the deprecation index it
 * matches is reported from the spec's home directory. A spec that runs into a deprecation of other code asserts it
 * with `toHaveTriggered()`, or that code guards its use.
 *
 * An exception is an `eslint-disable-next-line` comment with a reason of at least 20 characters. The rule reports a
 * shorter reason on the comment itself, which that disable does not cover. An `eslint-disable-line` or a block
 * `eslint-disable` covers its own line, so it hides a short reason.
 */

const { deprecationIndexFor, relativePath } = require('./utils/deprecation-index');
const { specHomeDirectory, directoryOf } = require('./utils/spec-files');

/** The helper of `test/_helper_/deprecations.ts` that this rule checks. */
const HELPER = 'allowDeprecation';

/** What the deprecation index writes for a placeholder of a message, which stands for any text at runtime. */
const PLACEHOLDER = '${…}';

/**
 * What the deprecation plugin writes after the subject of a component or prop message, see `deprecation.plugin.ts`.
 * The placeholder stands for the removal version, the comment of the `deprecated` option and `Used in: …`.
 */
const OPTION_MESSAGE_TAIL = ` and will be removed in Shopware ${PLACEHOLDER}`;

/** The kinds of indexed message that hold only the subject of the message the deprecation plugin reports. */
const SUBJECT_KINDS = new Set([
    'component',
    'prop',
]);

/** The shortest reason a disable of this rule takes, as for `@seeException` of `sw-test-rules/test-annotation`. */
const MIN_REASON_LENGTH = 20;

/** How much of a message a report quotes. */
const QUOTED_LENGTH = 80;

/**
 * `text` cut to the length a report quotes.
 */
function shorten(text) {
    return text.length > QUOTED_LENGTH ? `${text.slice(0, QUOTED_LENGTH)}…` : text;
}

/**
 * What a literal argument matches, as `allowDeprecation()` reads it: a string or a RegExp. `null` for any other node.
 */
function literalValueOf(node) {
    if (node?.type === 'Literal' && typeof node.value === 'string') {
        return node.value;
    }

    if (node?.type === 'Literal' && node.regex) {
        return new RegExp(node.regex.pattern, node.regex.flags);
    }

    return node?.type === 'TemplateLiteral' && node.expressions.length === 0 ? node.quasis[0].value.cooked : null;
}

/**
 * The value of the `const` that `identifier` names, when this file declares it. `null` for anything else.
 */
function constantValueOf(sourceCode, identifier) {
    for (let scope = sourceCode.getScope(identifier); scope; scope = scope.upper) {
        const variable = scope.set.get(identifier.name);

        if (variable) {
            const [definition] = variable.defs;
            const isConst = definition?.type === 'Variable' && definition.parent.kind === 'const';

            return isConst ? definition.node.init : null;
        }
    }

    return null;
}

/**
 * `{ value, node }` of the argument of an `allowDeprecation()` call: the string or RegExp it matches, and the literal
 * that writes it, also through a `const` of this file. `null` when lint cannot read it.
 */
function expectedOf(sourceCode, argument) {
    const node = argument?.type === 'Identifier' ? constantValueOf(sourceCode, argument) : argument;
    const value = literalValueOf(node);

    return value === null ? null : { value, node };
}

/**
 * The steps a match walks through an indexed message: each of its characters, and `null` for each placeholder.
 */
function stepsOf(message) {
    return message.split(PLACEHOLDER).flatMap((part, position) => (position === 0 ? [...part] : [null, ...part]));
}

/**
 * The positions in `steps` that `positions` reach without a character, as a placeholder may stand for no text.
 */
function withEmptyPlaceholders(steps, positions) {
    const reached = new Set(positions);

    // A Set visits the values added while it iterates, so this follows placeholders that come one after the other.
    reached.forEach((at) => {
        if (steps[at] === null) {
            reached.add(at + 1);
        }
    });

    return reached;
}

/**
 * Where a match at position `at` of `steps` goes with `character`: a placeholder takes it and stays, a matching
 * character moves on. `null` when the match ends there.
 */
function stepWith(steps, at, character) {
    if (steps[at] === null) {
        return { at, matched: false };
    }

    return steps[at] === character ? { at: at + 1, matched: true } : null;
}

/**
 * The positions of a match in `steps` after `character`, `before` and `after` the first character that matched the
 * message's own text.
 */
function advance(steps, positions, character) {
    const next = { before: new Set(), after: new Set() };

    [
        'before',
        'after',
    ].forEach((side) => {
        positions[side].forEach((at) => {
            const step = stepWith(steps, at, character);

            if (step) {
                next[side === 'after' || step.matched ? 'after' : 'before'].add(step.at);
            }
        });
    });

    return { before: withEmptyPlaceholders(steps, next.before), after: withEmptyPlaceholders(steps, next.after) };
}

/**
 * Whether `text` occurs in a message that the indexed `message` stands for, each placeholder standing for any text.
 * The occurrence covers at least one character outside of the placeholders, else it would occur in every message
 * with one.
 *
 * @example
 * occursIn('The prop "items"', 'The prop "${…}" of the component "sw-list"'); // true
 */
function occursIn(text, message) {
    if (!message.includes(PLACEHOLDER)) {
        return message.includes(text);
    }

    const steps = stepsOf(message);
    const start = { before: withEmptyPlaceholders(steps, steps.keys()), after: new Set() };
    const end = [...text].reduce((positions, character) => advance(steps, positions, character), start);

    return end.after.size > 0;
}

/**
 * The text of an indexed message as the runtime reports it, with `${…}` for each part that lint does not know.
 */
function runtimeTextOf(entry) {
    return SUBJECT_KINDS.has(entry.kind) ? `${entry.message}${OPTION_MESSAGE_TAIL}` : entry.message;
}

/**
 * Whether `allowDeprecation(expected)` allows the message whose `runtimeTextOf()` is `text`. A RegExp is tested on
 * `text` itself, with `${…}` for each placeholder.
 */
function allows(expected, text) {
    return typeof expected === 'string' ? occursIn(expected, text) : text.search(expected) !== -1;
}

/**
 * Whether a disable directive names the rule `ruleId`.
 */
function disablesRule(directive, ruleId) {
    return directive.type.startsWith('disable') && directive.value.split(',').some((name) => name.trim() === ruleId);
}

/** @type {import('eslint').Rule.RuleModule} */
module.exports = {
    meta: {
        type: 'problem',

        docs: {
            description: '`allowDeprecation()` only allows deprecations of the code its spec tests',
            recommended: true,
            url: 'https://github.com/shopware/shopware/blob/trunk/src/Administration/Resources/app/administration/technical-docs/07-testing/01-overview.md#deprecations',
        },

        schema: [],

        messages: {
            nonLiteral:
                'Pass the message as a string or RegExp literal, or a `const` of one in this file, so lint can tell ' +
                'whose deprecation it allows: `allowDeprecation(\'The component "sw-example" is deprecated\')`.',
            unknown:
                'No deprecation in `src/` reports a message that matches {{expected}}. ' +
                "Copy the start of the message from its guard, like `allowDeprecation('sw-example.oldMethod() is deprecated')`.",
            foreign:
                '{{expected}} allows `{{message}}`, which `{{directory}}` reports, not the code this spec tests. ' +
                'Assert it in the test with `expect(deprecations).toHaveTriggered(…)`, guard the use in that code, ' +
                'or move the allowance into its spec.',
            shortReason:
                `A disable of this rule needs a reason of at least ${MIN_REASON_LENGTH} characters that says why ` +
                'the spec allows a deprecation of other code, like `-- mounts every condition type, including the deprecated ones`.',
        },
    },

    create(context) {
        const { sourceCode } = context;
        const filename = context.physicalFilename ?? context.filename;
        const index = deprecationIndexFor(filename);

        /**
         * Reports every disable of this rule whose reason is too short to tell why the exception holds.
         */
        function checkDisableReasons() {
            sourceCode
                .getDisableDirectives()
                .directives.filter((directive) => disablesRule(directive, context.id))
                .filter((directive) => directive.justification.length < MIN_REASON_LENGTH)
                .forEach((directive) => {
                    context.report({ loc: directive.node.loc, messageId: 'shortReason' });
                });
        }

        if (index === null) {
            return { Program: checkDisableReasons };
        }

        const home = specHomeDirectory(relativePath(index.root, filename));
        const messages = index.messages.filter((entry) => entry.message !== null);

        /**
         * Reports an allowance that lint cannot read, that matches no known message, or that matches one that code
         * outside of the spec's home directory reports.
         */
        function checkAllowance(call) {
            const [argument] = call.arguments;
            const expected = expectedOf(sourceCode, argument);

            if (expected === null) {
                context.report({ node: argument ?? call, messageId: 'nonLiteral' });

                return;
            }

            const shown = shorten(sourceCode.getText(expected.node));
            const allowed = messages.filter((entry) => allows(expected.value, runtimeTextOf(entry)));
            const foreign = allowed.find((entry) => directoryOf(entry.file) !== home);

            if (allowed.length === 0) {
                context.report({ node: argument, messageId: 'unknown', data: { expected: shown } });
            } else if (foreign) {
                const data = { expected: shown, message: shorten(foreign.message), directory: directoryOf(foreign.file) };

                context.report({ node: argument, messageId: 'foreign', data });
            }
        }

        return {
            Program: checkDisableReasons,
            CallExpression(call) {
                if (call.callee.type === 'Identifier' && call.callee.name === HELPER) {
                    checkAllowance(call);
                }
            },
        };
    },
};
