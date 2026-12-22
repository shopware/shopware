/**
 * @sw-package framework
 *
 * `allowDeprecation()` lets a spec pass while the code it tests reports a deprecation, and it matches any message
 * that contains its text. So it stays in the spec of the deprecated code: every message of the deprecation index it
 * matches is reported from the spec's home directory. A spec that runs into a deprecation of other code asserts it
 * with `toHaveTriggered()`, or that code guards its use.
 *
 * An exception is an `eslint-disable-next-line` comment, and its reason says why.
 */

const { deprecationIndexFor, relativePath } = require('./utils/deprecation-index');
const { specHomeDirectory, directoryOf } = require('./utils/spec-files');
const { stringValue } = require('./upgrade-helpers/component-tags');

/** The helper of `test/_helper_/deprecations.ts` that this rule checks. */
const HELPER = 'allowDeprecation';

/** What the deprecation index writes for a placeholder of a message, which stands for any text at runtime. */
const PLACEHOLDER = '${…}';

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
    if (node?.type === 'Literal' && node.regex) {
        return new RegExp(node.regex.pattern, node.regex.flags);
    }

    return stringValue(node);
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
 * Whether `allowDeprecation(expected)` allows the indexed `message`. A string matches within the text between its
 * placeholders, a RegExp the message with `${…}` for each placeholder.
 */
function allows(expected, message) {
    if (typeof expected !== 'string') {
        return message.search(expected) !== -1;
    }

    return message.split(PLACEHOLDER).some((part) => part.includes(expected));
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
        },
    },

    create(context) {
        const { sourceCode } = context;
        const filename = context.physicalFilename ?? context.filename;
        const index = deprecationIndexFor(filename);

        if (index === null) {
            return {};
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
            const allowed = messages.filter((entry) => allows(expected.value, entry.message));
            const foreign = allowed.find((entry) => directoryOf(entry.file) !== home);

            if (allowed.length === 0) {
                context.report({ node: argument, messageId: 'unknown', data: { expected: shown } });
            } else if (foreign) {
                const data = { expected: shown, message: shorten(foreign.message), directory: directoryOf(foreign.file) };

                context.report({ node: argument, messageId: 'foreign', data });
            }
        }

        return {
            CallExpression(call) {
                if (call.callee.type === 'Identifier' && call.callee.name === HELPER) {
                    checkAllowance(call);
                }
            },
        };
    },
};
