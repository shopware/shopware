/**
 * @sw-package framework
 */

const { RuleTester } = require('eslint');
const vueParser = require('vue-eslint-parser');
const rule = require('./deprecation-branch-shape');

const marker = '// @deprecated tag:v6.8.0 - The old loading goes.';
const twigMarker = '{# @deprecated tag:v6.8.0 - The old tabs go. #}';

/** A template file as the twig-vue processor hands it to the Vue parser. */
function template(markup) {
    return {
        filename: 'test.html.twig',
        code: `<template>\n${markup}\n</template>`,
        languageOptions: { parser: vueParser },
    };
}

new RuleTester({
    languageOptions: {
        ecmaVersion: 2022,
        sourceType: 'module',
    },
}).run('deprecation-branch-shape', rule, {
    valid: [
        {
            name: 'the old branch behind a negated check',
            code: `${marker}\nif (!Shopware.Feature.isActive('V6_8_0_0')) { this.loadOld(); }`,
        },
        {
            name: 'the new branch first, the old one in the else',
            code: `${marker}\nif (this.feature.isActive('v6.8.0.0')) { this.load(); } else { this.loadOld(); }`,
        },
        {
            name: 'an early exit before the old code',
            code: `function load() {\n${marker}\nif (Shopware.Feature.isActive('V6_8_0_0')) { return; }\nloadOld();\n}`,
        },
        {
            name: 'a returned ternary',
            code: `function label() {\n${marker}\nreturn Shopware.Feature.isActive('V6_8_0_0') ? 'new' : 'old';\n}`,
        },
        {
            name: 'a ternary that initialises a variable',
            code: `${marker}\nconst label = this.feature.isActive('v6.8.0.0') ? 'new' : 'old';`,
        },
        {
            name: 'a ternary in an arrow body, marked in place',
            code: "const label = () => /* @deprecated tag:v6.8.0 - x */ Feature.isActive('V6_8_0_0') ? 'new' : 'old';",
        },
        {
            name: 'a ternary in a callback body, marked on itself',
            code: "items.forEach((item) => {\nitem.label = /* @deprecated tag:v6.8.0 - x */ Feature.isActive('V6_8_0_0') ? 'new' : 'old';\n});",
        },
        {
            name: 'a ternary as the value of a data() entry, marked on itself instead of on the entry',
            code: "export default { data() { return {\nlabel:\n// @deprecated tag:v6.8.0 - x\nthis.feature.isActive('v6.8.0.0') ? 'new' : 'old',\n}; } };",
        },
        {
            name: 'a ternary marked before its test in parentheses',
            code: "const label = (/* @deprecated tag:v6.8.0 - x */ !Feature.isActive('V6_8_0_0')) ? 'old' : 'new';",
        },
        {
            name: 'a flag that decides an or on its own',
            code: `${marker}\nif (Shopware.Feature.isActive('V6_8_0_0') || !usesOwnGetConfig) { this.load(); }`,
        },
        {
            name: 'a negated flag that decides an and on its own, as a statement',
            code: `${marker}\n!Shopware.Feature.isActive('V6_8_0_0') && this.loadOld();`,
        },
        {
            name: 'a negated flag after another operand',
            code: `${marker}\nif (hasTabs && !this.feature.isActive('v6.8.0.0')) { this.loadOld(); }`,
        },
        {
            name: 'a named flag beside the major flag',
            code: `${marker}\nif (!Shopware.Feature.isActive('V6_8_0_0') && Shopware.Feature.isActive('DOCUMENT_GENERATION_REWORK')) {}`,
        },
        {
            name: 'the flag on the first link of an else-if chain',
            code: `${marker}\nif (!Shopware.Feature.isActive('V6_8_0_0')) { a(); } else if (b) { c(); } else { d(); }`,
        },
        {
            name: 'an optional feature object',
            code: `${marker}\nif (this.feature?.isActive('v6.8.0.0')) { this.load(); }`,
        },
        {
            name: 'a branch in a computed deprecated for the same major',
            code: "export default { computed: {\n/** @private\n * @deprecated tag:v6.8.0 - Will be removed with `ruleFilter`. */\nruleFilterDeprecated() { if (Shopware.Feature.isActive('V6_8_0_0')) { return undefined; } return this.ruleFilter; },\n} };",
        },
        {
            name: 'a branch in an exported function deprecated for the same major',
            code: "/** @deprecated tag:v6.8.0 - x */\nexport function load() { if (!Feature.isActive('V6_8_0_0')) { loadOld(); } }",
        },
        {
            name: 'a ternary in a class method deprecated for the same major',
            code: "class Loader {\n/** @deprecated tag:v6.8.0 - x */\nlabel() { return Feature.isActive('V6_8_0_0') ? 'new' : 'old'; }\n}",
        },
        {
            name: 'a marker in a doc comment',
            code: "/** @deprecated tag:v6.8.0 - x */\nif (!Feature.isActive('V6_8_0_0')) {}",
        },
        {
            name: 'a named flag on its own, which no major removes',
            code: "const isEnabled = Shopware.Feature.isActive('DOCUMENT_GENERATION_REWORK');",
        },
        {
            name: 'an isActive() of something other than a feature object',
            code: "if (this.isActive('V6_8_0_0')) {}",
        },
        {
            ...template(
                `${twigMarker}\n<template v-if="!feature.isActive('v6.8.0.0')">old</template>\n<template v-else>new</template>`,
            ),
            name: 'a template whose old branch comes first',
        },
        {
            ...template(
                `${twigMarker}\n<template v-if="feature.isActive('v6.8.0.0')">new</template>\n<template v-else>old</template>`,
            ),
            name: 'a template whose new branch comes first',
        },
        {
            ...template(`${twigMarker}\n<div v-show="feature.isActive('v6.8.0.0') || isOpen"></div>`),
            name: 'a v-show the flag decides on its own',
        },
        {
            ...template(`${twigMarker}\n<mt-banner v-if="filter.name === 'states' && !feature.isActive('v6.8.0.0')" />`),
            name: 'a negated template flag after another operand',
        },
        {
            ...template(`${twigMarker}\n<sw-field :label="feature.isActive('v6.8.0.0') ? newLabel : oldLabel" />`),
            name: 'a ternary in a binding',
        },
        {
            ...template(
                `${twigMarker}\n<div v-if="!feature.isActive('v6.8.0.0')"></div>\n<div v-else-if="isOpen"></div>\n<div v-else></div>`,
            ),
            name: 'the flag on the first link of a v-else-if chain',
        },
        {
            ...template(
                `{% block sw_example_tabs %}\n<!-- @deprecated tag:v6.8.0 - x -->\n<template v-if="feature.isActive('v6.8.0.0')"></template>\n{% endblock %}`,
            ),
            name: 'an HTML comment as marker inside a block',
        },
        {
            ...template('<div v-if="feature.isActive(\'DOCUMENT_GENERATION_REWORK\')"></div>'),
            name: 'a named flag in a template',
        },
        {
            ...template("<span>{{ $feature.isActive('DOCUMENT_GENERATION_REWORK') ? newLabel : oldLabel }}</span>"),
            name: 'a named flag in an interpolation',
        },
        {
            ...template("<span>{# {{ feature.isActive('v6.8.0.0') }} #}</span>"),
            name: 'an interpolated check inside a Twig comment',
        },
        {
            ...template('<span>{{ "feature.isActive(\'v6.8.0.0\')" }}</span>'),
            name: 'a check written inside a string of an interpolation',
        },
    ],
    invalid: [
        {
            name: 'a flag that leaves the condition open',
            code: `${marker}\nif (this.feature.isActive('v6.8.0.0') && this.variant === 'tabs') {}`,
            errors: [
                {
                    message:
                        "`this.feature.isActive('v6.8.0.0') && this.variant === 'tabs'` stays open once v6.8.0.0 is active, " +
                        'so the major cannot remove the branch mechanically. Branch on the flag alone and keep the rest ' +
                        "inside: if (!this.feature.isActive('v6.8.0.0')) { …; return; }.",
                },
            ],
        },
        {
            name: 'a negated flag that leaves an or open',
            code: `${marker}\nif (!Shopware.Feature.isActive('V6_8_0_0') || isLegacy) {}`,
            errors: [{ messageId: 'undetermined' }],
        },
        {
            name: 'a major flag that needs a named flag beside it in the major',
            code: `${marker}\nif (Shopware.Feature.isActive('V6_8_0_0') && Shopware.Feature.isActive('DOCUMENT_GENERATION_REWORK')) {}`,
            errors: [{ messageId: 'undetermined' }],
        },
        {
            name: 'a returned flag',
            code: "function isNew() { return this.feature?.isActive('v6.8.0.0'); }",
            errors: [
                {
                    message:
                        'This check of v6.8.0.0 is read as a value, so the major cannot remove the code it switches ' +
                        "mechanically. Branch on the flag where that code is: if (!this.feature?.isActive('v6.8.0.0')) { …; return; }.",
                },
            ],
        },
        {
            name: 'a flag in a variable',
            code: "const followsShipmentsOnly = Shopware.Feature.isActive('v6.8.0.0');",
            errors: [{ messageId: 'flagAsValue' }],
        },
        {
            name: 'a flag as the default of ??',
            code: "function useV1(config) { return !(config?.useAxiosV1 ?? Shopware.Feature.isActive('V6_8_0_0')); }",
            errors: [{ messageId: 'flagAsValue' }],
        },
        {
            name: 'a flag passed as an argument',
            code: "toggle(Shopware.Feature.isActive('V6_8_0_0'));",
            errors: [{ messageId: 'flagAsValue' }],
        },
        {
            name: 'a flag assigned to a property',
            code: "this.isNew = Shopware.Feature.isActive('V6_8_0_0') || this.forced;",
            errors: [{ messageId: 'flagAsValue' }],
        },
        {
            name: 'two checks in one value, reported once',
            code: "const isNew = Feature.isActive('V6_8_0_0') || Feature.isActive('V6_8_0_0');",
            errors: [{ messageId: 'flagAsValue' }],
        },
        {
            name: 'the flag on a later link of an else-if chain',
            code: `if (isOpen) {} else if (Shopware.Feature.isActive('V6_8_0_0')) {}`,
            errors: [{ messageId: 'elseIfLink' }],
        },
        {
            name: 'a flag held in a variable',
            code: 'if (Shopware.Feature.isActive(flag)) {}',
            errors: [{ messageId: 'nonLiteralFlag' }],
        },
        {
            name: 'a branch without a marker',
            code: "if (!Shopware.Feature.isActive('V6_8_0_0')) { this.loadOld(); }",
            errors: [
                {
                    message:
                        'Mark this branch of V6_8_0_0 for removal with ' +
                        '`// @deprecated tag:v6.8.0 - <what the major removes>` directly above it.',
                },
            ],
        },
        {
            name: 'a branch in a callback of a deprecated member, which the member does not mark',
            code: "/** @deprecated tag:v6.8.0 - x */\nfunction load(items) { items.forEach(() => { if (!Feature.isActive('V6_8_0_0')) { loadOld(); } }); }",
            errors: [{ messageId: 'missingMarker' }],
        },
        {
            name: 'a branch in a member deprecated for another major, which the member does not mark',
            code: "export default { methods: {\n/** @deprecated tag:v6.9.0 - x */\nload() { if (!Shopware.Feature.isActive('V6_8_0_0')) { this.loadOld(); } },\n} };",
            errors: [{ messageId: 'missingMarker' }],
        },
        {
            name: "a branch with a marker of another major in a member of the flag's major",
            code: "/** @deprecated tag:v6.8.0 - x */\nfunction load() {\n// @deprecated tag:v6.9.0 - x\nif (!Feature.isActive('V6_8_0_0')) { loadOld(); }\n}",
            errors: [{ messageId: 'markerVersion' }],
        },
        {
            name: 'a malformed marker, which counts as none',
            code: "// @deprecated tag:v6.8 - x\nif (!Feature.isActive('V6_8_0_0')) {}",
            errors: [{ messageId: 'missingMarker' }],
        },
        {
            name: 'a ternary without a marker on its statement',
            code: "const label = Feature.isActive('V6_8_0_0') ? 'new' : 'old';",
            errors: [{ messageId: 'missingMarker' }],
        },
        {
            name: 'a marker of another major',
            code: "// @deprecated tag:v6.9.0 - x\nif (!Shopware.Feature.isActive('V6_8_0_0')) {}",
            errors: [
                {
                    message:
                        'This branch checks V6_8_0_0, but its marker names v6.9.0. ' +
                        'Write `@deprecated tag:v6.8.0` instead.',
                },
            ],
        },
        {
            ...template('<template v-if="hasTabs && feature.isActive(\'v6.8.0.0\')"></template>'),
            name: 'a template flag that leaves the condition open',
            errors: [
                {
                    message:
                        "`hasTabs && feature.isActive('v6.8.0.0')` stays open once v6.8.0.0 is active, so the major " +
                        'cannot remove the branch mechanically. Branch on the flag alone and keep the rest inside: ' +
                        '<template v-if="!feature.isActive(\'v6.8.0.0\')">…</template><template v-else>…</template>.',
                },
            ],
        },
        {
            ...template('<sw-button :disabled="!feature.isActive(\'v6.8.0.0\')" />'),
            name: 'a template flag bound to a prop',
            errors: [{ messageId: 'flagAsValue' }],
        },
        {
            ...template("<span>{{ feature.isActive('v6.8.0.0') }}</span>"),
            name: 'a template flag in an interpolation',
            errors: [
                {
                    message:
                        'This check of v6.8.0.0 is in a `{{ }}` interpolation, where every check is read as a value, ' +
                        'so the major cannot remove the code it switches mechanically. Branch on the flag where that ' +
                        'code is: <template v-if="!feature.isActive(\'v6.8.0.0\')">…</template><template v-else>…</template>.',
                },
            ],
        },
        {
            ...template(`${twigMarker}\n<span>{{ feature.isActive('v6.8.0.0') ? newLabel : oldLabel }}</span>`),
            name: 'a ternary in an interpolation, which Twig templates keep as text',
            errors: [{ messageId: 'flagAsValue' }],
        },
        {
            ...template('<div v-if="isOpen"></div>\n<div v-else-if="feature.isActive(\'v6.8.0.0\')"></div>'),
            name: 'a template flag on a later link of a v-else-if chain',
            errors: [{ messageId: 'elseIfLink' }],
        },
        {
            ...template('<div v-if="feature.isActive(flagName)"></div>'),
            name: 'a template flag held in a variable',
            errors: [{ messageId: 'nonLiteralFlag' }],
        },
        {
            ...template('<template v-if="!feature.isActive(\'v6.8.0.0\')"></template>'),
            name: 'a template branch without a marker',
            errors: [
                {
                    message:
                        'Mark this branch of v6.8.0.0 for removal with ' +
                        '`{# @deprecated tag:v6.8.0 - <what the major removes> #}` directly above it.',
                },
            ],
        },
        {
            ...template(
                `${twigMarker}\n{% block sw_example_tabs %}\n<template v-if="feature.isActive('v6.8.0.0')"></template>\n{% endblock %}`,
            ),
            name: 'a template marker above the block instead of the branch',
            errors: [{ messageId: 'missingMarker' }],
        },
        {
            ...template(`{# @deprecated tag:v6.9.0 - x #}\n<template v-if="feature.isActive('v6.8.0.0')"></template>`),
            name: 'a template marker of another major',
            errors: [{ messageId: 'markerVersion' }],
        },
    ],
});

new RuleTester({
    languageOptions: { parser: require('@typescript-eslint/parser'), ecmaVersion: 2022, sourceType: 'module' },
}).run('deprecation-branch-shape (TypeScript)', rule, {
    valid: [
        {
            name: 'a check behind a non-null assertion',
            code: `${marker}\nif (!this.feature!.isActive('v6.8.0.0')) { this.loadOld(); }`,
        },
    ],
    invalid: [
        {
            name: 'a flag in a typed variable',
            code: "const isNew = Shopware.Feature.isActive('V6_8_0_0') as boolean;",
            errors: [{ messageId: 'flagAsValue' }],
        },
    ],
});
