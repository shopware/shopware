/**
 * @sw-package framework
 */

const fs = require('fs');
const path = require('path');
const { RuleTester } = require('eslint');
const vueParser = require('vue-eslint-parser');
const rule = require('../no-unguarded-deprecated-use');
const { writeAdministration } = require('../utils/administration.fixture');
const { FILES } = require('./administration.fixture');

const root = writeAdministration(FILES, 'no-unguarded-deprecated-use-');

const oldBranch = '<template v-if="!feature.isActive(\'v6.8.0.0\')">';
const unguardedShape = '`<template v-if="!feature.isActive(\'v6.8.0.0\')">…</template>`';
const silenceShape = '`<sw-silence-deprecations flag="V6_8_0_0">` around the element';
const wrapperShape = "a private `deprecated…` wrapper that reads it in `Shopware.Feature.silence('V6_8_0_0', () => …)`";

/**
 * A template of the fixture as the twig-vue processor hands it to the Vue parser, `sw-host` unless named.
 */
function template(markup, component = 'sw-host') {
    return {
        filename: path.join(root, `src/app/${component}/${component}.html.twig`),
        code: `<template>\n${markup}\n</template>`,
        languageOptions: { parser: vueParser },
    };
}

describe('no-unguarded-deprecated-use in templates', () => {
    afterAll(() => {
        fs.rmSync(root, { recursive: true, force: true });
    });

    new RuleTester({
        languageOptions: {
            ecmaVersion: 2022,
            sourceType: 'module',
        },
    }).run('no-unguarded-deprecated-use', rule, {
        valid: [
            {
                name: 'a deprecated component in the old branch on the first level of a silence',
                ...template(
                    `${oldBranch}\n<sw-silence-deprecations flag="V6_8_0_0">\n<div><sw-old-card /></div>\n</sw-silence-deprecations>\n</template>`,
                ),
            },
            {
                name: 'a silence in the v-else of the new branch',
                ...template(
                    '<mt-card v-if="feature.isActive(\'v6.8.0.0\')" />\n<sw-silence-deprecations v-else flag="V6_8_0_0"><sw-old-card /></sw-silence-deprecations>',
                ),
            },
            {
                name: 'a deprecated prop passed in a silenced old branch',
                ...template(
                    `${oldBranch}\n<sw-silence-deprecations flag="V6_8_0_0"><sw-field :legacy="true" /></sw-silence-deprecations>\n</template>`,
                ),
            },
            {
                name: 'an old usage that the component opts out of',
                ...template('<sw-switch use-new />\n<sw-switch :use-new="isNew" />'),
            },
            {
                name: 'an old usage of a later major in a silenced branch of an earlier one',
                ...template(
                    `${oldBranch}\n<sw-silence-deprecations flag="V6_9_0_0"><sw-switch /></sw-silence-deprecations>\n</template>`,
                ),
            },
            {
                name: 'a handler in the old branch',
                ...template(`${oldBranch}\n<mt-button @click="onOldSave" />\n</template>`),
            },
            {
                name: 'a wrapper binding with a marker that names the attribute',
                ...template('{# @deprecated tag:v6.8.0 - Remove `:total`. #}\n<mt-text :total="deprecatedOldTotal" />'),
            },
            {
                name: 'a handler with a marker that names the event, among other comments',
                ...template(
                    '{# @deprecated tag:v6.8.0 - remove `@click` #}\n<!-- the old save -->\n<mt-button @click="onOldSave" />',
                ),
            },
            {
                name: 'a handler with a marker that names the member',
                ...template(
                    '{# @deprecated tag:v6.8.0 - `onOldSave` goes with the old save. #}\n<mt-button @click="onOldSave" />',
                ),
            },
            {
                name: 'a handler with a marker of an earlier major, which removes the attribute first',
                ...template('{# @deprecated tag:v6.8.0 - Remove `@click`. #}\n<mt-button @click="onLaterSave" />'),
            },
            {
                name: 'a wrapper before the check in the v-if of its own element, which the major removes with it',
                ...template('<p v-if="deprecatedOldTotal && !feature.isActive(\'v6.8.0.0\')" />'),
            },
            {
                name: 'a wrapper after the check in the v-if of its own element, which the major skips',
                ...template('<p v-if="feature.isActive(\'v6.8.0.0\') || deprecatedOldTotal" />'),
            },
            {
                name: 'a wrapper binding in the old branch, which needs no marker',
                ...template(`${oldBranch}\n<mt-text :total="deprecatedOldTotal" />\n</template>`),
            },
            {
                name: 'a deprecated member without a guard, which states why under a disable comment',
                ...template('<sw-select @search="onSearch" />'),
            },
            {
                name: 'a v-for alias with the name of a deprecated member',
                ...template('<div v-for="oldTotal in list" :key="oldTotal">{{ oldTotal }}</div>'),
            },
            {
                name: 'a wrapper in an interpolation, which reports nothing',
                ...template('<p>{{ deprecatedOldTotal }}</p>'),
            },
            {
                name: 'an arrow parameter in an interpolation with the name of a deprecated member',
                ...template('<p>{{ list.map(({ oldTotal }) => oldTotal) }}</p>'),
            },
            {
                name: 'an interpolation in a Twig comment',
                ...template('<p>{# {{ oldTotal }} #}</p>'),
            },
            {
                name: 'a deprecated component silenced in a deprecated component',
                ...template(
                    '<sw-silence-deprecations flag="V6_8_0_0"><sw-old-card /></sw-silence-deprecations>',
                    'sw-retired',
                ),
            },
        ],

        invalid: [
            {
                name: 'a deprecated component that renders in the major',
                ...template('<sw-old-card />'),
                errors: [
                    {
                        messageId: 'unguarded',
                        data: { what: 'The component `<sw-old-card>`', version: 'v6.8.0', shape: unguardedShape },
                        line: 2,
                    },
                ],
            },
            {
                name: 'v-show, which still renders in the major',
                ...template('<sw-old-card v-show="!feature.isActive(\'v6.8.0.0\')" />'),
                errors: [{ messageId: 'unguarded' }],
            },
            {
                name: 'a deprecated component in the old branch that nothing silences',
                ...template(`${oldBranch}\n    <sw-old-card />\n</template>`),
                errors: [
                    {
                        messageId: 'unsilenced',
                        data: { what: 'The component `<sw-old-card>`', version: 'v6.8.0', shape: silenceShape },
                        suggestions: [
                            {
                                messageId: 'wrapInSilence',
                                data: { flag: 'V6_8_0_0' },
                                output: `<template>\n${oldBranch}\n    <sw-silence-deprecations flag="V6_8_0_0">\n    <sw-old-card />\n    </sw-silence-deprecations>\n</template>\n</template>`,
                            },
                        ],
                    },
                ],
            },
            {
                name: 'a repeated deprecated component, which a wrapper would change',
                ...template(`${oldBranch}\n<sw-old-card v-for="card in cards" :key="card" />\n</template>`),
                errors: [{ messageId: 'unsilenced', suggestions: [] }],
            },
            {
                name: 'a deprecated component below another component of the silence',
                ...template(
                    `${oldBranch}\n<sw-silence-deprecations flag="V6_8_0_0"><mt-card><sw-old-card /></mt-card></sw-silence-deprecations>\n</template>`,
                ),
                errors: [
                    {
                        messageId: 'unsilenced',
                        suggestions: [
                            {
                                messageId: 'wrapInSilence',
                                output: `<template>\n${oldBranch}\n<sw-silence-deprecations flag="V6_8_0_0"><mt-card><sw-silence-deprecations flag="V6_8_0_0">\n<sw-old-card />\n</sw-silence-deprecations></mt-card></sw-silence-deprecations>\n</template>\n</template>`,
                            },
                        ],
                    },
                ],
            },
            {
                name: 'a silence of another major',
                ...template(
                    `${oldBranch}\n<sw-silence-deprecations flag="V6_9_0_0"><sw-old-card /></sw-silence-deprecations>\n</template>`,
                ),
                errors: [
                    {
                        messageId: 'unsilenced',
                        suggestions: [
                            {
                                messageId: 'wrapInSilence',
                                output: `<template>\n${oldBranch}\n<sw-silence-deprecations flag="V6_9_0_0"><sw-silence-deprecations flag="V6_8_0_0">\n<sw-old-card />\n</sw-silence-deprecations></sw-silence-deprecations>\n</template>\n</template>`,
                            },
                        ],
                    },
                ],
            },
            {
                name: 'a deprecated prop passed in the major, bound or plain',
                ...template('<sw-field :legacy="true" />\n<sw-field legacy />'),
                errors: [
                    {
                        messageId: 'unguarded',
                        data: { what: 'The prop `legacy` of `<sw-field>`', version: 'v6.8.0', shape: unguardedShape },
                    },
                    { messageId: 'unguarded' },
                ],
            },
            {
                name: 'an old usage in the major',
                ...template('<sw-switch />\n<sw-switch :use-new="false" />'),
                errors: [
                    {
                        messageId: 'unguarded',
                        data: {
                            what: 'The old usage of `<sw-switch>`',
                            version: 'v6.9.0',
                            shape: '`<template v-if="!feature.isActive(\'v6.9.0.0\')">…</template>`',
                        },
                    },
                    { messageId: 'unguarded' },
                ],
            },
            {
                name: 'an old usage that the major never reaches, outside of a branch',
                ...template('<sw-tip />'),
                errors: [
                    {
                        messageId: 'unsilenced',
                        data: { what: 'The old usage of `<sw-tip>`', version: 'v6.8.0', shape: silenceShape },
                        suggestions: [
                            {
                                messageId: 'wrapInSilence',
                                output: '<template>\n<sw-silence-deprecations flag="V6_8_0_0">\n<sw-tip />\n</sw-silence-deprecations>\n</template>',
                            },
                        ],
                    },
                ],
            },
            {
                name: 'a guarded computed read in the major, in a directive and in an interpolation',
                ...template('<p v-if="oldTotal">{{ oldTotal }}</p>'),
                errors: [
                    {
                        messageId: 'unguarded',
                        data: { what: '`sw-host.oldTotal`', version: 'v6.8.0', shape: unguardedShape },
                    },
                    { messageId: 'unguarded', line: 2, column: 23 },
                ],
            },
            {
                name: 'a guarded read before the check in the v-if of its own element, which runs in the major',
                ...template('<p v-if="oldTotal && !feature.isActive(\'v6.8.0.0\')" />'),
                errors: [
                    {
                        messageId: 'unguarded',
                        data: { what: '`sw-host.oldTotal`', version: 'v6.8.0', shape: unguardedShape },
                    },
                ],
            },
            {
                name: 'a guarded read after the check in the v-if of its own element, which only runs before the major',
                ...template('<p v-if="!feature.isActive(\'v6.8.0.0\') && oldTotal" />'),
                errors: [
                    {
                        messageId: 'unsilenced',
                        data: { what: '`sw-host.oldTotal`', version: 'v6.8.0', shape: wrapperShape },
                    },
                ],
            },
            {
                name: 'a guarded read before the check in the v-else-if of its own element',
                ...template('<p v-if="total" />\n<p v-else-if="oldTotal && !feature.isActive(\'v6.8.0.0\')" />'),
                errors: [{ messageId: 'unguarded' }],
            },
            {
                name: 'a guarded read in a v-else-if after a link that is always true in the major',
                ...template('<p v-if="feature.isActive(\'v6.8.0.0\')" />\n<p v-else-if="oldTotal" />'),
                errors: [{ messageId: 'unsilenced' }],
            },
            {
                name: 'a guarded read in the v-if of an element inside the old branch',
                ...template(`${oldBranch}\n<p v-if="oldTotal" />\n</template>`),
                errors: [{ messageId: 'unsilenced' }],
            },
            {
                name: 'a guarded computed read in the old branch, which only a wrapper silences',
                ...template(`${oldBranch}\n<p>{{ oldTotal }}</p>\n</template>`),
                errors: [
                    {
                        messageId: 'unsilenced',
                        data: { what: '`sw-host.oldTotal`', version: 'v6.8.0', shape: wrapperShape },
                    },
                ],
            },
            {
                name: 'a handler in the major without a marker',
                ...template('<mt-button @click="onOldSave" />'),
                errors: [
                    {
                        messageId: 'unmarkedBinding',
                        data: {
                            what: '`sw-host.onOldSave()`',
                            version: 'v6.8.0',
                            marker: '{# @deprecated tag:v6.8.0 - Remove `@click`. #}',
                        },
                    },
                ],
            },
            {
                name: 'a handler with a marker of a later major',
                ...template('{# @deprecated tag:v6.9.0 - Remove `@click`. #}\n<mt-button @click="onOldSave" />'),
                errors: [{ messageId: 'unmarkedBinding' }],
            },
            {
                name: 'a handler with a marker that names something else',
                ...template(
                    '{# @deprecated tag:v6.8.0 - Remove `:label`. #}\n<mt-button :label="label" @click="onOldSave" />',
                ),
                errors: [{ messageId: 'unmarkedBinding' }],
            },
            {
                name: 'a wrapper binding in the major without a marker',
                ...template('<mt-text :total="deprecatedOldTotal" />'),
                errors: [
                    {
                        messageId: 'unmarkedBinding',
                        data: {
                            what: '`sw-host.deprecatedOldTotal`',
                            version: 'v6.8.0',
                            marker: '{# @deprecated tag:v6.8.0 - Remove `:total`. #}',
                        },
                    },
                ],
            },
            {
                name: 'a call of an injected service in an interpolation',
                ...template('<p>{{ orderApi.toggle() }}</p>'),
                errors: [
                    {
                        messageId: 'unguarded',
                        data: { what: '`orderService.toggle()`', version: 'v6.8.0', shape: unguardedShape },
                    },
                ],
            },
            {
                name: 'an inherited member in the template of an extend child',
                ...template('<p>{{ oldTotal }}</p>', 'sw-child'),
                errors: [
                    {
                        messageId: 'unguarded',
                        data: { what: '`sw-host.oldTotal`', version: 'v6.8.0', shape: unguardedShape },
                    },
                ],
            },
            {
                name: 'a deprecated component in a deprecated component, which still has to silence it',
                ...template('<sw-old-card />', 'sw-retired'),
                errors: [
                    {
                        messageId: 'unsilenced',
                        suggestions: [
                            {
                                messageId: 'wrapInSilence',
                                output: '<template>\n<sw-silence-deprecations flag="V6_8_0_0">\n<sw-old-card />\n</sw-silence-deprecations>\n</template>',
                            },
                        ],
                    },
                ],
            },
        ],
    });
});
