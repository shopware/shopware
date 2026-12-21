/**
 * @sw-package framework
 *
 * The sweep of a major as an autofix: it keeps the side of each branch that runs with the major flag on, and removes
 * the `it.deprecated()` tests, guarded or private members and marked template attributes of the major. With
 * `removeUnused` it also removes the declarations these removals leave unused. What it cannot remove, it reports.
 * `npm run codemod:sweep-major` runs it, the lint never; technical-docs/05-global-object/02-feature-flags-deprecations.md
 * says what it changes and what it leaves to a person.
 */

const fs = require('fs');
const path = require('path');
const {
    stringValue,
    featureCheckOf,
    majorVersionOf,
    conditionOf,
    operandsOf,
    majorTruth,
    directiveMajorTruth,
    endsWithExit,
} = require('./utils/flag-conditions');
const { USAGE, usageOf, interpolatedMajorChecks } = require('./utils/flag-branches');
const {
    isFunction,
    enclosingFunction,
    commentMarkerVersions,
    leadingMarkerVersions,
    scriptMarkerAnchors,
} = require('./utils/script-markers');
const { TEMPLATE_COMMENT, templateCommentsAbove, templateMarkerAnchor } = require('./utils/template-markers');
const { jestTestOf, isTestFile, isSpecFile, holdsTest, suiteBodyOf, isEmptySuite } = require('./utils/spec-files');
const { staticName, fileHeaderComment, fileMarkerVersions } = require('./utils/script-scopes');
const { keyName, optionVersion } = require('./utils/deprecation-index');
const { isPure, unusedDeclarations } = require('./utils/unused-declarations');
const { escapeRegExp } = require('./utils/escape-reg-exp');
const {
    lineStart,
    indentAt,
    startsLine,
    hasBlankLine,
    isFileComment,
    removalRange,
    removeComment,
    reindent,
    attachedCommentsStart,
    removeStatements,
    statementListOf,
    replaceStatement,
    ternarySideText,
} = require('./utils/branch-fixes');

/** The guard call a deprecated member starts with. */
const GUARD_NAME = 'triggerDeprecationOrThrow';

/** Nodes whose doc comment documents the node itself, so it stays when a branch in them goes. */
const DOCUMENTED_NODES = new Set([
    'Property',
    'MethodDefinition',
    'PropertyDefinition',
    'FunctionDeclaration',
    'ClassDeclaration',
]);

/** A line of a doc comment without text, like ` *`. */
const BLANK_DOC_LINE = /^[ \t]*\*?[ \t]*$/;

/** The last line of a doc comment, which only closes it. */
const CLOSING_DOC_LINE = /^[ \t]*\*\/$/;

/** The directives of template attributes that bind or handle, which a marker can name for removal. */
const BINDING_DIRECTIVES = new Set([
    'bind',
    'on',
    'model',
]);

/** Template text of only whitespace and comments, which may stand between the links of a `v-if` chain. */
const BLANK_TEMPLATE_TEXT = new RegExp(`^(?:\\s|${TEMPLATE_COMMENT.source})*$`);

/** A Twig tag, like `{% endblock %}`, which the Vue parser of a Twig template leaves out of the element tree. */
const TWIG_TAG = /\{%(?:[^%]|%(?!\}))*%\}/;

/**
 * The wordings of an element marker that tell the sweep to remove what it names, with the names in group 1:
 * ``Remove `:rule-filter`.`` and ``The `agentic-commerce-export-config` binding will be removed.``
 */
const REMOVAL_WORDINGS = [
    /@deprecated\s+tag:\S+\s+-\s+remove\s+(`[^`]+`(?:\s*(?:,|and)\s*`[^`]+`)*)/i,
    /@deprecated\s+tag:\S+\s+-\s+the\s+(`[^`]+`(?:\s*(?:,|and)\s*`[^`]+`)*)\s+(?:binding|handler|attribute|element)s?\s+(?:is|are|will\s+be)\s+removed/i,
];

/**
 * The names an element marker asks the sweep to remove, like `[':rule-filter']`. `null` when its wording asks for
 * something else, like a replacement.
 */
function removalNamesOf(comment) {
    const match = REMOVAL_WORDINGS.map((wording) => wording.exec(comment)).find(Boolean);

    return match ? [...match[1].matchAll(/`([^`]+)`/g)].map(([, name]) => name) : null;
}

/**
 * Whether `statement` is a `return;` without a value.
 */
function isBareReturn(statement) {
    return statement?.type === 'ReturnStatement' && statement.argument === null;
}

/**
 * Whether `block` is the body of a function, where a `return;` at its end does nothing.
 */
function isFunctionBody(block) {
    return block.type === 'BlockStatement' && /Function/.test(block.parent.type);
}

/**
 * Whether every operand of `condition` that runs before its last check of `version` is free of side effects, so
 * removing the decided condition drops no code that ran.
 */
function isPureBeforeCheck(condition, version) {
    const operands = operandsOf(condition);
    const lastCheck = operands.findLastIndex((operand) => {
        const flag = featureCheckOf(operand)?.flag;

        return flag ? majorVersionOf(flag) === version : false;
    });

    return operands.slice(0, lastCheck).every(isPure);
}

/**
 * The major whose runtime guard `fn` starts with, like `v6.8.0` for
 * `Shopware.Feature.triggerDeprecationOrThrow('V6_8_0_0', '…')`. `null` when it starts with none.
 */
function guardVersionOf(fn) {
    const first = fn?.body?.type === 'BlockStatement' ? fn.body.body[0] : null;
    const call = first?.type === 'ExpressionStatement' ? first.expression : null;
    const callee = call?.type === 'CallExpression' ? staticName(call.callee) : null;
    const flag = callee?.split('.').at(-1) === GUARD_NAME ? stringValue(call.arguments[0]) : null;

    return flag ? majorVersionOf(flag) : null;
}

/**
 * The major whose runtime guard a member has: the guard its function starts with, also inside a wrapper like
 * `debounce()` or in the getter of a computed, or the `deprecated` option of a prop. `null` without one.
 */
function memberGuardVersion(member) {
    const { value } = member;

    if (value?.type === 'CallExpression') {
        return value.arguments.map(guardVersionOf).find(Boolean) ?? null;
    }

    if (value?.type !== 'ObjectExpression') {
        return guardVersionOf(value);
    }

    const option = (name) => value.properties.find((property) => keyName(property.key) === name)?.value;
    const deprecated = option('deprecated');

    return deprecated ? optionVersion(deprecated) : guardVersionOf(option('get'));
}

/**
 * Whether `object` is the object a component's `data()` returns, whose entries are state, not members.
 */
function isDataObject(object) {
    const { parent } = object;
    const fn = parent.type === 'ReturnStatement' ? enclosingFunction(parent) : parent;

    return isFunction(fn) && fn.parent.type === 'Property' && keyName(fn.parent.key) === 'data';
}

/**
 * Whether two ranges share text.
 */
function overlaps(a, b) {
    return a[0] < b[1] && b[0] < a[1];
}

/**
 * Whether `outer` holds all of `inner`.
 */
function contains(outer, inner) {
    return outer[0] <= inner[0] && inner[1] <= outer[1];
}

/**
 * Whether two of `fixes` change the same text, which ESLint refuses to apply as one fix.
 */
function overlapEachOther(fixes) {
    const sorted = [...fixes].sort((a, b) => a.range[0] - b.range[0]);

    return sorted.some((fix, index) => index > 0 && fix.range[0] < sorted[index - 1].range[1]);
}

/**
 * The range all fixes of a plan touch.
 */
function spanOf(fixes) {
    return [Math.min(...fixes.map((fix) => fix.range[0])), Math.max(...fixes.map((fix) => fix.range[1]))];
}

/**
 * The directive `name` of an element, like its `v-if`. `undefined` when it has none.
 */
function directiveOf(element, name) {
    return element.startTag.attributes.find(
        (attribute) => attribute.directive && attribute.key.name.name === name && !attribute.key.argument,
    );
}

/**
 * The elements that follow `element` in its `v-if` chain, the `v-else-if` and `v-else` links. Only whitespace and
 * comments may stand between the links of a chain.
 */
function chainAfter(element) {
    const siblings = element.parent.children;
    const links = [];

    for (const sibling of siblings.slice(siblings.indexOf(element) + 1)) {
        if (sibling.type === 'VText' && BLANK_TEMPLATE_TEXT.test(sibling.value)) {
            continue;
        }

        const isLink = sibling.type === 'VElement' && (directiveOf(sibling, 'else-if') || directiveOf(sibling, 'else'));

        if (!isLink) {
            break;
        }

        links.push(sibling);

        if (directiveOf(sibling, 'else')) {
            break;
        }
    }

    return links;
}

/**
 * Whether a Twig tag stands between two links of the `v-if` chain of `element`, like a `v-else` in the next
 * `{% block %}`. An extension that overrides that block keeps its own copy of the link, so the sweep leaves such a
 * chain.
 */
function chainCrossesTwig(text, element) {
    const chain = [
        element,
        ...chainAfter(element),
    ];

    return chain.slice(1).some((link, index) => {
        const between = text.slice(chain[index].range[1], link.range[0]).replace(TEMPLATE_COMMENT, ' ');

        return TWIG_TAG.test(between);
    });
}

/**
 * Whether later links of a `v-if` chain follow `element`, its `v-if` or a `v-else-if`, so removing it would hand its
 * place in the chain to the next link.
 */
function hasLaterLinks(element) {
    const holdsChain = directiveOf(element, 'if') || directiveOf(element, 'else-if');

    return Boolean(holdsChain) && chainAfter(element).length > 0;
}

/**
 * The `v-if` element that starts the chain `element` is a later link of. `null` for an element outside a chain.
 */
function chainHeadOf(element) {
    if (!directiveOf(element, 'else') && !directiveOf(element, 'else-if')) {
        return null;
    }

    const siblings = element.parent.children.slice(0, element.parent.children.indexOf(element));
    const head = siblings.reverse().find((sibling) => sibling.type === 'VElement' && directiveOf(sibling, 'if'));

    return head ?? null;
}

/** @type {import('eslint').Rule.RuleModule} */
module.exports = {
    meta: {
        type: 'suggestion',

        docs: {
            description: 'Removes what a major deprecated once its flag is on for good. A codemod, not a lint rule.',
            recommended: false,
            url: 'https://github.com/shopware/shopware/blob/trunk/src/Administration/Resources/app/administration/technical-docs/05-global-object/02-feature-flags-deprecations.md#sweeping-a-major',
        },

        fixable: 'code',

        schema: [
            {
                type: 'object',
                properties: {
                    version: { type: 'string', pattern: '^v\\d+\\.\\d+\\.0$' },
                    removeUnused: { type: 'boolean' },
                },
                required: ['version'],
                additionalProperties: false,
            },
        ],

        messages: {
            branch: '{{version}} keeps only the side of this branch that runs with {{flag}} on.',
            deprecatedTest: '{{version}} removes this `it.deprecated()` test.',
            emptyDescribe: 'This `describe()` has no test left, so it goes with its hooks.',
            member: '{{version}} removes `{{name}}`, which is marked for it.',
            binding: '{{version}} removes `{{name}}`, which the marker above the element names.',
            unusedDeclaration: '`{{name}}` is unused once the code of the major is gone.',
            undetermined:
                'The sweep leaves this branch: `{{condition}}` stays open with {{flag}} on. Rewrite it by hand.',
            sideEffectBeforeCheck:
                'The sweep leaves this branch: `{{condition}}` runs code before it checks {{flag}}, which removing ' +
                'the branch would drop. Rewrite it by hand.',
            flagAsValue: 'The sweep leaves this check of {{flag}}, which is read as a value. Replace it by hand.',
            elseIfLink:
                'The sweep leaves this check of {{flag}} on a later link of an else-if chain. Rewrite the chain by hand.',
            memberInUse:
                'The sweep keeps `{{name}}`, marked for {{version}}, because this file or its template still uses it. ' +
                'Remove the uses first.',
            unresolvedMarker:
                'The marker names `{{name}}`, which is no binding, handler or tag of this element. Remove it by hand.',
            tangled: 'The sweep cannot change this in one edit. Change it by hand.',
            headerMarker: '{{version}} removes the marker of its deprecated tests from the file header.',
            emptySpecFile:
                'This spec has no test. `npm run codemod:sweep-major` deletes it when it removed the last one, ' +
                'delete it by hand otherwise.',
            specWithoutTest:
                'This spec has no test of its own, only calls that may register some. ' +
                'Delete it by hand if they register none.',
        },
    },

    create(context) {
        const { sourceCode } = context;
        const { text } = sourceCode;
        const { version, removeUnused = false } = context.options[0];
        const isSpec = isSpecFile(context.filename);
        const scriptPlans = [];
        const templatePlans = [];
        const checkedConditions = new Set();
        let templateText;

        /**
         * Plans a report: one with `fixes` touches their span, one without is left for a person, and so is one whose
         * fixes overlap.
         */
        function plan(plans, report, fixes = null) {
            if (fixes && overlapEachOther(fixes)) {
                plans.push({ range: report.node.range, report: { node: report.node, messageId: 'tangled' } });

                return;
            }

            if (!fixes) {
                plans.push({ range: report.node?.range ?? [0, 0], report });

                return;
            }

            plans.push({ range: spanOf(fixes), report: { ...report, fix: () => fixes } });
        }

        /**
         * Reports the planned changes that do not touch each other, outer ones first. The others come in the next
         * pass, after the outer ones changed the text. Reports without a fix inside a planned change are dropped.
         */
        function flush(plans) {
            const fixable = plans
                .filter(({ report }) => report.fix)
                .sort((a, b) => a.range[0] - b.range[0] || b.range[1] - a.range[1]);
            const accepted = [];

            fixable.forEach((candidate) => {
                if (!accepted.some((other) => overlaps(other.range, candidate.range))) {
                    accepted.push(candidate);
                }
            });

            accepted.forEach(({ report }) => context.report(report));
            plans
                .filter(({ report, range }) => !report.fix && !accepted.some((other) => contains(other.range, range)))
                .forEach(({ report }) => context.report(report));
        }

        /**
         * The marker comments of `version` directly above `anchor`, up to a blank line or the file header. A member
         * keeps its doc comment, which documents the member rather than the branch.
         */
        function scriptMarkersAbove(anchor) {
            if (DOCUMENTED_NODES.has(anchor.type)) {
                return [];
            }

            const markers = [];
            let start = anchor.range[0];

            for (const comment of sourceCode.getCommentsBefore(anchor).reverse()) {
                if (hasBlankLine(text, comment.range[1], start) || isFileComment(comment)) {
                    break;
                }

                if (commentMarkerVersions(comment).includes(version)) {
                    markers.push(comment);
                }

                start = comment.range[0];
            }

            return markers;
        }

        /**
         * `fixes` and the fixes that delete the marker comments at `markerRanges`, except those `fixes` remove already.
         */
        function withoutMarkers(fixes, markerRanges) {
            const left = markerRanges.filter((range) => !fixes.some((fix) => contains(fix.range, range)));

            return [...fixes, ...left.map(([start, end]) => removeComment(text, start, end))];
        }

        /**
         * The fixes that keep the side of an `if` that runs in the major. After a side that exits, the statements
         * that follow in the same list are dead and go too, except function declarations, which are hoisted.
         */
        function ifFixes(statement, kept) {
            const list = statementListOf(statement);
            const exits = kept && endsWithExit(kept) && list;
            const after = exits ? list.slice(list.indexOf(statement) + 1) : [];
            const dead = after.filter((other) => other.type !== 'FunctionDeclaration');
            const keepsHoisted = dead.length !== after.length;
            const options = {};
            let keptSide = kept;

            if (exits && !keepsHoisted && isFunctionBody(statement.parent)) {
                const statements = kept.type === 'BlockStatement' ? kept.body : [kept];

                keptSide = isBareReturn(statements.at(-1)) && statements.length === 1 ? null : kept;
                options.statements = isBareReturn(statements.at(-1)) ? statements.slice(0, -1) : undefined;
            }

            const deadRuns = dead.reduce((runs, other) => {
                const run = runs.at(-1);
                const follows = run && after.indexOf(other) === after.indexOf(run.at(-1)) + 1;

                return follows ? [...runs.slice(0, -1), [...run, other]] : [...runs, [other]];
            }, []);

            if (!keptSide && dead.length > 0) {
                // As one removal, because two would tidy the same blank line and overlap.
                const start = attachedCommentsStart(sourceCode, statement);

                return [{ range: removalRange(text, start, dead.at(-1).range[1]), text: '' }];
            }

            return [
                replaceStatement(sourceCode, statement, keptSide, options),
                ...deadRuns.map((run) => removeStatements(sourceCode, run)),
            ];
        }

        /**
         * The fixes that keep the side of a script branch that runs in the major: of an `if`, a ternary or a
         * short-circuit statement.
         */
        function scriptBranchFixes(condition, value) {
            const { parent } = condition;

            if (parent.type === 'IfStatement') {
                return ifFixes(parent, value ? parent.consequent : parent.alternate);
            }

            if (parent.type === 'ConditionalExpression') {
                const side = value ? parent.consequent : parent.alternate;

                return [{ range: parent.range, text: ternarySideText(text, parent, side) }];
            }

            // A short-circuit statement the flag decides does nothing in the major.
            return [replaceStatement(sourceCode, parent, null)];
        }

        /**
         * Plans the sweep of a script branch the major flag decides, with the marker comments above it.
         */
        function planScriptBranch(condition, value, data) {
            const markers = [...new Set(scriptMarkerAnchors(condition).flatMap(scriptMarkersAbove))];
            const fixes = withoutMarkers(
                scriptBranchFixes(condition, value),
                markers.map((comment) => comment.range),
            );

            plan(scriptPlans, { node: condition, messageId: 'branch', data }, fixes);
        }

        /**
         * Where the template comments directly above `offset` start, without a blank line between them.
         */
        function attachedTemplateCommentsStart(offset) {
            let start = offset;

            for (const comment of templateCommentsAbove(text, offset).reverse()) {
                if (hasBlankLine(text, comment.end, start)) {
                    break;
                }

                start = comment.start;
            }

            return start;
        }

        /**
         * The fix that removes an element with the template comments directly above it.
         */
        function removeElement(element) {
            const start = attachedTemplateCommentsStart(element.range[0]);

            return { range: removalRange(text, start, element.range[1]), text: '' };
        }

        /**
         * The ranges of the marker comments of `version` directly above an element, up to a blank line.
         */
        function templateMarkerRanges(element) {
            const start = attachedTemplateCommentsStart(element.range[0]);

            return templateCommentsAbove(text, element.range[0])
                .filter((comment) => comment.start >= start && comment.versions.includes(version))
                .map((comment) => [comment.start, comment.end]);
        }

        /**
         * The fix that removes an attribute with the whitespace before it.
         */
        function removeAttribute(attribute) {
            const before = text.slice(0, attribute.range[0]);

            return { range: [before.trimEnd().length, attribute.range[1]], text: '' };
        }

        /**
         * The fix that keeps an element whose condition is gone: a `<template>` that only carried `attribute`
         * gives way to its content, one level up; any other element only loses `attribute`.
         */
        function keepElement(element, attribute) {
            const isBareTemplate =
                element.name === 'template' && element.endTag && element.startTag.attributes.length === 1;

            if (!isBareTemplate) {
                return removeAttribute(attribute);
            }

            const contentStart = element.startTag.range[1];
            const contentEnd = element.endTag.range[0];
            const content = text.slice(contentStart, contentEnd);

            if (content.trim() === '') {
                return removeElement(element);
            }

            const innerStart = contentStart + /^\s*/.exec(content)[0].length;
            const innerEnd = contentStart + content.trimEnd().length;
            const inner = text.slice(innerStart, innerEnd);
            const indent = indentAt(text, element.range[0]);
            const reindented = reindent(inner, innerStart, indentAt(text, innerStart), indent, []);
            const ownsLine = startsLine(text, element.range[0]);
            const start = ownsLine ? lineStart(text, element.range[0]) : element.range[0];

            return { range: [start, element.range[1]], text: `${ownsLine ? indent : ''}${reindented}` };
        }

        /**
         * The fixes of a `v-if` the major flag decides: keep the element and drop the rest of its chain, or remove
         * it and let the next link of the chain take its place.
         */
        function vIfFixes(element, attribute, value) {
            const [next, ...rest] = chainAfter(element);

            if (value) {
                return [
                    keepElement(element, attribute),
                    ...[next, ...rest].filter(Boolean).map(removeElement),
                ];
            }

            if (!next) {
                return [removeElement(element)];
            }

            const elseAttribute = directiveOf(next, 'else');

            if (elseAttribute) {
                return [removeElement(element), keepElement(next, elseAttribute)];
            }

            const elseIf = directiveOf(next, 'else-if');

            return [removeElement(element), { range: elseIf.key.range, text: 'v-if' }];
        }

        /**
         * The fixes that keep the side of a template branch that runs in the major: of a `v-if`, a `v-show`, or a
         * ternary in a binding. `null` when the edit would break the `v-if` chain of the element.
         */
        function templateBranchFixes(condition, value) {
            if (condition.parent.type === 'ConditionalExpression') {
                const ternary = condition.parent;
                const side = value ? ternary.consequent : ternary.alternate;

                return [{ range: ternary.range, text: ternarySideText(text, ternary, side) }];
            }

            const attribute = condition.parent.parent;
            const element = attribute.parent.parent;

            if (attribute.key.name.name !== 'show') {
                return chainCrossesTwig(text, element) ? null : vIfFixes(element, attribute, value);
            }

            if (value) {
                return [removeAttribute(attribute)];
            }

            return hasLaterLinks(element) ? null : [removeElement(element)];
        }

        /**
         * Plans the sweep of a template branch the major flag decides, with the marker comments above its element.
         */
        function planTemplateBranch(condition, value, data) {
            const fixes = templateBranchFixes(condition, value);
            const anchor = templateMarkerAnchor(condition);

            if (!fixes) {
                plan(templatePlans, { node: condition, messageId: 'tangled' });

                return;
            }

            const markers = anchor.type === 'VElement' ? templateMarkerRanges(anchor) : [];

            plan(templatePlans, { node: condition, messageId: 'branch', data }, withoutMarkers(fixes, markers));
        }

        /**
         * Plans the sweep of a feature check of the major: the branch it decides, or a report of a shape the sweep
         * cannot remove.
         */
        function planCheck(call, inTemplate) {
            const check = featureCheckOf(call);

            if (!check?.flag || majorVersionOf(check.flag) !== version) {
                return;
            }

            const condition = conditionOf(call);

            if (checkedConditions.has(condition)) {
                return;
            }

            checkedConditions.add(condition);

            const plans = inTemplate ? templatePlans : scriptPlans;
            const usage = usageOf(condition);
            const data = { flag: check.flag, version };

            if (usage !== USAGE.branch) {
                plan(plans, { node: condition, messageId: usage === USAGE.value ? 'flagAsValue' : 'elseIfLink', data });

                return;
            }

            const { value } = majorTruth(condition, version);

            if (value === null || !isPureBeforeCheck(condition, version)) {
                const shown = sourceCode.getText(condition).replace(/\s+/g, ' ');
                const messageId = value === null ? 'undetermined' : 'sideEffectBeforeCheck';

                plan(plans, { node: condition, messageId, data: { ...data, condition: shown } });

                return;
            }

            if (inTemplate) {
                planTemplateBranch(condition, value, data);
            } else {
                planScriptBranch(condition, value, data);
            }
        }

        /**
         * Plans the removal of an `it.deprecated()` test of the major.
         */
        function planDeprecatedTest(call) {
            const test = jestTestOf(call);
            const isOfMajor =
                test?.kind === 'deprecated' && test.flags.some((flag) => flag && majorVersionOf(flag) === version);

            if (isOfMajor && call.parent.type === 'ExpressionStatement') {
                const report = { node: call, messageId: 'deprecatedTest', data: { version } };

                plan(scriptPlans, report, [removeStatements(sourceCode, [call.parent])]);
            }
        }

        /**
         * Plans the removal of a `describe()` without a test, unless a suite around it is empty too and goes as a
         * whole.
         */
        function planEmptySuite(statement) {
            const isEmpty = (candidate) => {
                const body = suiteBodyOf(candidate);

                return body !== null && isEmptySuite(body.body, sourceCode.visitorKeys);
            };

            if (!isEmpty(statement)) {
                return;
            }

            for (let current = statement.parent; current; current = current.parent) {
                if (current.type === 'ExpressionStatement' && isEmpty(current)) {
                    return;
                }
            }

            const report = { node: statement, messageId: 'emptyDescribe' };

            plan(scriptPlans, report, [removeStatements(sourceCode, [statement])]);
        }

        /**
         * The text of the template the script imports from a relative path, without its comments. An empty text
         * when it imports none; `null` when the file cannot be read, so nothing counts as unused.
         */
        function importedTemplateText() {
            if (templateText !== undefined) {
                return templateText;
            }

            const source = sourceCode.ast.body
                .filter((statement) => statement.type === 'ImportDeclaration')
                .map((statement) => statement.source.value)
                .find((value) => value.startsWith('.') && value.endsWith('.html.twig'));

            try {
                const file = source ? path.resolve(path.dirname(context.filename), source) : null;

                // A space keeps the words on either side of a comment apart
                templateText = file ? fs.readFileSync(file, 'utf8').replace(TEMPLATE_COMMENT, ' ') : '';
            } catch {
                templateText = null;
            }

            return templateText;
        }

        /**
         * Whether the script outside `member`, or the template it imports, still names `name`.
         */
        function isUsedOutside(name, member) {
            const isOutside = (token) => token.range[1] <= member.range[0] || token.range[0] >= member.range[1];
            const namesIt = (token) =>
                (token.type === 'Identifier' && token.value === name) ||
                (token.type === 'String' && token.value.slice(1, -1) === name);
            const template = importedTemplateText();
            const word = new RegExp(`(?<![\\w$-])${escapeRegExp(name)}(?![\\w$-])`);
            const inTemplate = template === null || word.test(template);

            return inTemplate || sourceCode.ast.tokens.some((token) => isOutside(token) && namesIt(token));
        }

        /**
         * Plans the removal of a member marked for the major that has a runtime guard or is `@private`, with its doc
         * comment and the comma after it.
         */
        function planMember(member) {
            const isMember =
                member.type !== 'Property' || (member.parent.type === 'ObjectExpression' && !isDataObject(member.parent));
            const name = isMember ? keyName(member.key) : null;

            if (!name || !leadingMarkerVersions(sourceCode, member).includes(version)) {
                return;
            }

            const isPrivate = sourceCode.getCommentsBefore(member).some((comment) => /@private\b/.test(comment.value));

            if (memberGuardVersion(member) !== version && !isPrivate) {
                return;
            }

            if (isUsedOutside(name, member)) {
                plan(scriptPlans, { node: member.key, messageId: 'memberInUse', data: { name, version } });

                return;
            }

            const comma = sourceCode.getTokenAfter(member);
            const end = comma?.value === ',' ? comma.range[1] : member.range[1];
            const start = attachedCommentsStart(sourceCode, member);
            const report = { node: member.key, messageId: 'member', data: { name, version } };

            plan(scriptPlans, report, [{ range: removalRange(text, start, end), text: '' }]);
        }

        /**
         * Whether a template attribute binds or handles under `name`, like `:rule-filter` or `@loading-change`, which
         * a marker may name by its whole key or its argument.
         */
        function isNamedAttribute(attribute, name) {
            if (!attribute.directive) {
                return attribute.key.rawName === name;
            }

            const { argument } = attribute.key;
            const binds = BINDING_DIRECTIVES.has(attribute.key.name.name);

            return binds && (sourceCode.getText(attribute.key) === name || argument?.rawName === name);
        }

        /**
         * Whether the `v-if`, `v-else-if` or `v-show` of an element, or of the head of its chain, checks the major
         * flag. A marker above such an element belongs to the branch.
         */
        function isFlagBranch(element) {
            const checks = (candidate) =>
                ['if', 'else-if', 'show'].some((name) => directiveMajorTruth(directiveOf(candidate, name), version));
            const head = chainHeadOf(element);

            return checks(element) || (head !== null && checks(head));
        }

        /**
         * Plans the removal of what a marker above an element names for the major, `` `<tag>` `` for the element
         * itself, or a report of the names that match nothing.
         */
        function planElementMarkers(element) {
            const markers = templateCommentsAbove(text, element.range[0])
                .filter((comment) => comment.versions.includes(version))
                .map((comment) => ({ comment, names: removalNamesOf(comment.text) }))
                .filter(({ names }) => names !== null);

            if (markers.length === 0 || isFlagBranch(element)) {
                return;
            }

            markers.forEach(({ comment, names }) => {
                const resolved = names.map((name) => ({
                    name,
                    removesElement: name === `<${element.rawName}>`,
                    attributes: element.startTag.attributes.filter((attribute) => isNamedAttribute(attribute, name)),
                }));
                const unresolved = resolved.find(
                    ({ removesElement, attributes }) => !removesElement && attributes.length === 0,
                );
                const loc = {
                    start: sourceCode.getLocFromIndex(comment.start),
                    end: sourceCode.getLocFromIndex(comment.end),
                };

                const removesElement = resolved.some((name) => name.removesElement);
                const range = [comment.start, comment.end];

                if (unresolved) {
                    const data = { name: unresolved.name };

                    templatePlans.push({ range, report: { loc, messageId: 'unresolvedMarker', data } });

                    return;
                }

                if (removesElement && hasLaterLinks(element)) {
                    templatePlans.push({ range, report: { loc, messageId: 'tangled' } });

                    return;
                }

                const report = { loc, messageId: 'binding', data: { name: names.join('`, `'), version } };
                const fixes = removesElement
                    ? [removeElement(element)]
                    : [
                          { range: removalRange(text, comment.start, comment.end), text: '' },
                          ...resolved.flatMap(({ attributes }) => attributes).map(removeAttribute),
                      ];

                plan(templatePlans, report, fixes);
            });
        }

        /**
         * Plans the removal of the declarations the sweep left unused.
         */
        function planUnused() {
            unusedDeclarations(sourceCode).forEach(({ statement, names, edit }) => {
                const report = { node: statement, messageId: 'unusedDeclaration', data: { name: names.join('`, `') } };

                plan(scriptPlans, report, [edit ?? removeStatements(sourceCode, [statement])]);
            });
        }

        /**
         * The text of the file header without its marker lines of `version`, and without the blank line above one
         * that a blank line or the end of the comment follows.
         */
        function headerWithoutMarkers(header) {
            const lines = sourceCode.getText(header).split('\n');
            const isMarker = (line) => !line.includes('*/') && commentMarkerVersions({ value: line }).includes(version);
            const isGap = (line) => line === undefined || BLANK_DOC_LINE.test(line) || CLOSING_DOC_LINE.test(line);

            return lines
                .filter((line, index) => {
                    const isGapAboveMarker =
                        BLANK_DOC_LINE.test(line) && isMarker(lines[index + 1] ?? '') && isGap(lines[index + 2]);

                    return !isMarker(line) && !isGapAboveMarker;
                })
                .join('\n');
        }

        /**
         * Plans the removal of the marker of the major from the header of a spec whose deprecated tests of the
         * major go in this pass. The header marker marks every test of the spec, like a marker above each.
         */
        function planHeaderMarker() {
            const header = fileHeaderComment(sourceCode);
            const removesTests = scriptPlans.some(({ report }) => report.messageId === 'deprecatedTest');

            if (!header || !removesTests || !fileMarkerVersions(sourceCode).includes(version)) {
                return;
            }

            const report = { loc: header.loc, messageId: 'headerMarker', data: { version } };

            plan(scriptPlans, report, [{ range: header.range, text: headerWithoutMarkers(header) }]);
        }

        /**
         * Reports a spec without a test: one the sweep runner deletes, or one whose calls may register tests.
         */
        function checkSpecFile(program) {
            const { visitorKeys } = sourceCode;

            if (!isTestFile(context.filename)) {
                return;
            }

            if (isEmptySuite(program.body, visitorKeys)) {
                context.report({ loc: { line: 1, column: 0 }, messageId: 'emptySpecFile' });
            } else if (!program.body.some((statement) => holdsTest(statement, visitorKeys))) {
                context.report({ loc: { line: 1, column: 0 }, messageId: 'specWithoutTest' });
            }
        }

        const scriptVisitor = {
            CallExpression(call) {
                planCheck(call, false);
                planDeprecatedTest(call);
            },
            ExpressionStatement(statement) {
                if (isSpec) {
                    planEmptySuite(statement);
                }
            },
            'Property, MethodDefinition, PropertyDefinition'(member) {
                if (!isSpec) {
                    planMember(member);
                }
            },
            'Program:exit'(program) {
                if (removeUnused) {
                    planUnused();
                }

                if (isSpec) {
                    planHeaderMarker();
                }

                flush(scriptPlans);
                checkSpecFile(program);
            },
        };

        if (!sourceCode.parserServices?.defineTemplateBodyVisitor || !sourceCode.ast.templateBody) {
            return scriptVisitor;
        }

        return sourceCode.parserServices.defineTemplateBodyVisitor(
            {
                CallExpression: (call) => planCheck(call, true),
                VElement(element) {
                    if (element !== sourceCode.ast.templateBody) {
                        planElementMarkers(element);
                    }
                },
                VText(textNode) {
                    interpolatedMajorChecks(textNode)
                        .filter(({ flag }) => majorVersionOf(flag) === version)
                        .forEach(({ flag }) => {
                            plan(templatePlans, { node: textNode, messageId: 'flagAsValue', data: { flag, version } });
                        });
                },
                'VElement:exit'(element) {
                    if (element === sourceCode.ast.templateBody) {
                        flush(templatePlans);
                    }
                },
            },
            scriptVisitor,
        );
    },
};
