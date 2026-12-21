/**
 * @sw-package framework
 *
 * Keeps every `Feature.silence(flag, callback)` call in a shape that shows which major it silences and cannot throw
 * on a returned promise: a major flag as a string literal, an inline synchronous callback, and a block body when the
 * result is unused. See `technical-docs/05-global-object/02-feature-flags-deprecations.md`.
 */

/** A major flag in either spelling, `V6_8_0_0` or `v6.8.0.0`, with one separator throughout. */
const MAJOR_FLAG = /^v\d+([._])\d+\1\d+\1\d+$/i;

/** The call shape the messages point to. */
const SILENCE_SNIPPET = "Shopware.Feature.silence('V6_8_0_0', () => { … })";

/** Keywords that make a statement starting with them a declaration, so an expression there needs parentheses. */
const DECLARATION_KEYWORDS = new Set(['function', 'class']);

/**
 * Whether `call` is `Feature.silence(…)`, also when reached through `Shopware.Feature`.
 */
function isSilenceCall(call) {
    const { callee } = call;

    if (callee.type !== 'MemberExpression' || callee.computed || callee.property.name !== 'silence') {
        return false;
    }

    const { object } = callee;

    return (
        (object.type === 'Identifier' && object.name === 'Feature') ||
        (object.type === 'MemberExpression' && !object.computed && object.property.name === 'Feature')
    );
}

/**
 * Whether `node` is a major flag written as a string literal.
 */
function isMajorFlagLiteral(node) {
    return node?.type === 'Literal' && typeof node.value === 'string' && MAJOR_FLAG.test(node.value);
}

/**
 * Whether `node` is a function written in place, so lint sees what it silences.
 */
function isInlineFunction(node) {
    return node?.type === 'ArrowFunctionExpression' || node?.type === 'FunctionExpression';
}

/**
 * Whether `callback` returns the value of an expression body instead of running a block.
 */
function hasExpressionBody(callback) {
    return callback.type === 'ArrowFunctionExpression' && callback.body.type !== 'BlockStatement';
}

/**
 * Whether `callback` may drop its result: a declared return type other than `void` would then miss its value.
 */
function mayDropResult(callback) {
    return !callback.returnType || callback.returnType.typeAnnotation.type === 'TSVoidKeyword';
}

/** @type {import('eslint').Rule.RuleModule} */
module.exports = {
    meta: {
        type: 'problem',

        docs: {
            description: '`Feature.silence()` takes a literal major flag and an inline, synchronous callback',
            recommended: true,
            url: 'https://github.com/shopware/shopware/blob/trunk/src/Administration/Resources/app/administration/technical-docs/05-global-object/02-feature-flags-deprecations.md',
        },

        fixable: 'code',

        schema: [],

        messages: {
            flag: `Pass a major flag as a string literal: ${SILENCE_SNIPPET}.`,
            callback: `Write the callback in place, so the silenced code is visible here: ${SILENCE_SNIPPET}.`,
            async:
                'Feature.silence() throws on the promise an async callback returns. ' +
                'Assign the promise in a synchronous callback and await it outside: ' +
                "`Shopware.Feature.silence('V6_8_0_0', () => { loading = this.load(); }); await loading;`.",
            expressionBody:
                'The result is unused, so give the callback a block body: `() => { this.oldMethod(); }`. ' +
                'An override may return a promise, and Feature.silence() throws on it.',
        },
    },

    create(context) {
        const { sourceCode } = context;

        /**
         * Rewrites the expression body of `callback` into a block that runs it as a statement.
         * Parentheses around the body stay, so an object literal does not turn into a block, and a function or
         * class expression gets them, so it does not turn into a declaration.
         */
        function toBlockBody(fixer, callback) {
            const arrow = sourceCode.getTokenBefore(callback.body, (token) => token.value === '=>');
            const body = sourceCode.text.slice(arrow.range[1], callback.range[1]).trim();
            const statement = DECLARATION_KEYWORDS.has(sourceCode.getTokenAfter(arrow).value) ? `(${body})` : body;

            return fixer.replaceTextRange([arrow.range[1], callback.range[1]], ` { ${statement}; }`);
        }

        /**
         * Reports a flag that is no major flag literal, so the call shows which major it silences.
         */
        function checkFlag(call) {
            const [flag] = call.arguments;

            if (!isMajorFlagLiteral(flag)) {
                context.report({ node: flag ?? call, messageId: 'flag' });
            }
        }

        /**
         * Reports a callback that is not inline or async, and fixes an expression body whose result is dropped,
         * unless the callback declares a return type other than `void`.
         */
        function checkCallback(call) {
            const callback = call.arguments[1];

            if (!isInlineFunction(callback)) {
                context.report({ node: callback ?? call, messageId: 'callback' });

                return;
            }

            if (callback.async) {
                context.report({ node: callback, messageId: 'async' });

                return;
            }

            if (call.parent.type === 'ExpressionStatement' && hasExpressionBody(callback)) {
                context.report({
                    node: callback.body,
                    messageId: 'expressionBody',
                    fix: mayDropResult(callback) ? (fixer) => toBlockBody(fixer, callback) : null,
                });
            }
        }

        return {
            CallExpression(call) {
                if (isSilenceCall(call)) {
                    checkFlag(call);
                    checkCallback(call);
                }
            },
        };
    },
};
