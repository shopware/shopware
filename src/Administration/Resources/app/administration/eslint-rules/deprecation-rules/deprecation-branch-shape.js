/**
 * @sw-package framework
 *
 * Keeps every check of a major flag in a shape the major removes mechanically: a branch the flag decides on its own,
 * with a `@deprecated tag:` marker of the flag's major directly above it. At the major, the side that runs with the
 * flag active stays and the rest goes, without rewriting logic. The shapes are listed in
 * coding-guidelines/administration/feature-flags-and-deprecations.md.
 */

const { featureCheckOf, majorVersionOf, conditionOf, majorTruth } = require('./utils/flag-conditions');
const { USAGE, usageOf, interpolatedMajorChecks } = require('./utils/flag-branches');
const { branchMarkerVersions, memberMarkerVersions } = require('./utils/script-markers');
const { templateMarkersAbove, templateMarkerAnchor } = require('./utils/template-markers');

/** How `flagAsValue` says that a check is read as a value, in a script or a directive and in an interpolation. */
const VALUE_READING = 'is read as a value';
const INTERPOLATION_READING = 'is in a `{{ }}` interpolation, where every check is read as a value';

/**
 * The branch a report suggests instead, written with the check as the code has it.
 */
function suggestedShape(checkText, inTemplate) {
    if (inTemplate) {
        return `<template v-if="!${checkText}">…</template><template v-else>…</template>`;
    }

    return `if (!${checkText}) { …; return; }`;
}

/** @type {import('eslint').Rule.RuleModule} */
module.exports = {
    meta: {
        type: 'problem',

        docs: {
            description:
                'A major flag check is a branch the flag decides on its own, with a removal marker above it, ' +
                'so the major removes it mechanically',
            recommended: true,
            url: 'https://github.com/shopware/shopware/blob/trunk/coding-guidelines/administration/feature-flags-and-deprecations.md#removable-flag-branches',
        },

        schema: [],

        messages: {
            undetermined:
                '`{{condition}}` stays open once {{flag}} is active, so the major cannot remove the branch ' +
                'mechanically. Branch on the flag alone and keep the rest inside: {{shape}}.',
            flagAsValue:
                'This check of {{flag}} {{reading}}, so the major cannot remove the code it switches ' +
                'mechanically. Branch on the flag where that code is: {{shape}}.',
            elseIfLink:
                'This check of {{flag}} is a later link of an else-if chain, so the major cannot remove it without ' +
                'rewriting the chain. Branch on the flag around the whole chain: {{shape}}.',
            nonLiteralFlag:
                "Write the flag as a string literal, like `isActive('V6_8_0_0')`, so lint sees which flag decides " +
                'the branch.',
            missingMarker: 'Mark this branch of {{flag}} for removal with `{{marker}}` directly above it.',
            markerVersion:
                'This branch checks {{flag}}, but its marker names {{announced}}. ' +
                'Write `@deprecated tag:{{version}}` instead.',
        },
    },

    create(context) {
        const { sourceCode } = context;
        // A condition with two checks, like `isActive(A) || isActive(B)`, is reported once.
        const checkedConditions = new Set();

        /**
         * The `@deprecated tag:` versions of the comments directly above the branch of `condition` itself.
         */
        function ownMarkerVersions(condition, inTemplate) {
            if (inTemplate) {
                const anchor = templateMarkerAnchor(condition);

                return templateMarkersAbove(sourceCode.text, anchor.range[0]).map((marker) => marker.version);
            }

            return branchMarkerVersions(sourceCode, condition);
        }

        /**
         * Whether the script branch runs directly in a member whose doc comment marks it `@deprecated` for `version`,
         * so the major deletes the branch with the whole member. A member of another major does not mark the branch.
         */
        function isRemovedWithMember(branch, version) {
            return memberMarkerVersions(sourceCode, branch).includes(version);
        }

        /**
         * Reports a decided branch whose marker is missing or names another major than the flag.
         */
        function checkMarker(condition, check, version, inTemplate) {
            const versions = ownMarkerVersions(condition, inTemplate);

            if (versions.includes(version)) {
                return;
            }

            if (versions.length > 0) {
                context.report({
                    node: condition,
                    messageId: 'markerVersion',
                    data: { flag: check.flag, version, announced: versions.join(', ') },
                });

                return;
            }

            if (!inTemplate && isRemovedWithMember(condition.parent, version)) {
                return;
            }

            const marker = inTemplate
                ? `{# @deprecated tag:${version} - <what the major removes> #}`
                : `// @deprecated tag:${version} - <what the major removes>`;

            context.report({ node: condition, messageId: 'missingMarker', data: { flag: check.flag, marker } });
        }

        /**
         * Reports a condition around a major flag check that the major cannot remove mechanically as it is.
         */
        function checkCondition(condition, check, inTemplate) {
            const usage = usageOf(condition);
            const data = {
                flag: check.flag,
                reading: VALUE_READING,
                shape: suggestedShape(sourceCode.getText(check.call), inTemplate),
            };

            if (usage !== USAGE.branch) {
                const messageId = usage === USAGE.value ? 'flagAsValue' : 'elseIfLink';

                context.report({ node: condition, messageId, data });

                return;
            }

            const { version, value } = majorTruth(condition, majorVersionOf(check.flag));

            if (value === null) {
                const text = sourceCode.getText(condition).replace(/\s+/g, ' ');

                context.report({ node: condition, messageId: 'undetermined', data: { ...data, condition: text } });

                return;
            }

            checkMarker(condition, check, version, inTemplate);
        }

        /**
         * Checks a feature call of the script or the template.
         */
        function checkCall(call, inTemplate) {
            const check = featureCheckOf(call);

            if (!check) {
                return;
            }

            if (check.flag === null) {
                context.report({ node: call.arguments[0] ?? call, messageId: 'nonLiteralFlag' });

                return;
            }

            const condition = conditionOf(call);

            if (majorVersionOf(check.flag) === null || checkedConditions.has(condition)) {
                return;
            }

            checkedConditions.add(condition);
            checkCondition(condition, check, inTemplate);
        }

        /**
         * Reports the major flag checks in the interpolations of a Twig text, which no branch decides on.
         */
        function checkInterpolations(text) {
            interpolatedMajorChecks(sourceCode, text).forEach((check) => {
                const shape = suggestedShape(sourceCode.getText(check.call), true);
                const data = { flag: check.flag, reading: INTERPOLATION_READING, shape };

                context.report({ node: text, messageId: 'flagAsValue', data });
            });
        }

        const scriptVisitor = {
            CallExpression: (call) => checkCall(call, false),
        };

        if (!sourceCode.parserServices?.defineTemplateBodyVisitor) {
            return scriptVisitor;
        }

        return sourceCode.parserServices.defineTemplateBodyVisitor(
            {
                CallExpression: (call) => checkCall(call, true),
                VText: checkInterpolations,
            },
            scriptVisitor,
        );
    },
};
