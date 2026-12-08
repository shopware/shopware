/**
 * @sw-package framework
 */

describe("no-agentic-commerce-ui", () => {
    const { RuleTester } = require('eslint');
    const rule = require('./upgrade-6-8-todo-rules')['no-agentic-commerce-ui'];
    const data = require('./upgrade-6-8-todo-data')['no-agentic-commerce-ui'];

    const member = (name) => data.members.find((entry) => entry.name === name).message;
    const TRACKING = data.components['sw-agentic-commerce-tracking-config'];
    const DEFAULTS = data.globals[0].message;
    const ROUTE = data.literals[0].message;
    const scriptTodo = (text) => `// TODO Codemod(6.8, agentic-commerce-ui): ${text}`;
    const twigTodo = (text) => `{# TODO Codemod(6.8, agentic-commerce-ui): ${text} #}`;

    const invalidScript = (name, code, messages) => ({
        name,
        code,
        output: [...messages.map(scriptTodo), code].join('\n'),
        errors: messages.map((message) => ({ message })),
    });

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('no-agentic-commerce-ui (script)', rule, {
        valid: [
            { name: 'ignores the agentic files views, which stay', code: "Component.override('sw-sales-channel-detail-agentic-files', {});\nComponent.override('sw-sales-channel-detail-agentic-file', {});" },
            { name: 'ignores the agentic files routes', code: "this.$router.push({ name: 'sw.sales.channel.detail.agenticFiles' });" },
            { name: 'ignores isAgenticCommerce outside the sales channel components', code: "Component.override('acme-channel', { computed: { a() { return this.isAgenticCommerce; } } });" },
            { name: 'ignores the other sales channel type ids', code: 'const id = Shopware.Defaults.productComparisonTypeId;' },
        ],
        invalid: [
            {
                name: 'marks the members of the sales channel components',
                code: [
                    "Component.override('sw-sales-channel-detail-base', {",
                    '    methods: {',
                    '        getAgenticCommerceExportCardTitle(element) {',
                    "            return this.isAgenticCommerce ? element.title : '';",
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                output: [
                    "Component.override('sw-sales-channel-detail-base', {",
                    '    methods: {',
                    `        ${scriptTodo(member('getAgenticCommerceExportCardTitle'))}`,
                    '        getAgenticCommerceExportCardTitle(element) {',
                    `            ${scriptTodo(member('isAgenticCommerce'))}`,
                    "            return this.isAgenticCommerce ? element.title : '';",
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                errors: [{ message: member('getAgenticCommerceExportCardTitle') }, { message: member('isAgenticCommerce') }],
            },
            invalidScript('marks the tracking config component', "Component.override('sw-agentic-commerce-tracking-config', {});", [TRACKING]),
            {
                name: 'marks the sales channel type id',
                code: 'const { Defaults } = Shopware;\nconst isAgentic = typeId === Defaults.agenticCommerceTypeId;',
                output: ['const { Defaults } = Shopware;', scriptTodo(DEFAULTS), 'const isAgentic = typeId === Defaults.agenticCommerceTypeId;'].join('\n'),
                errors: [{ message: DEFAULTS }],
            },
            invalidScript('marks the integration route', "this.$router.push({ name: 'sw.sales.channel.detail.agenticCommerceIntegration' });", [ROUTE]),
        ],
    });

    new RuleTester({ languageOptions: { parser: require('vue-eslint-parser'), ecmaVersion: 2022 } }).run('no-agentic-commerce-ui (template)', rule, {
        valid: [
            {
                name: 'ignores the agentic files tab',
                filename: '/plugin/src/sw-sales-channel-detail/sw-sales-channel-detail.html.twig',
                code: "<template>\n    <sw-tabs-item :route=\"{ name: 'sw.sales.channel.detail.agenticFiles' }\" />\n</template>",
            },
        ],
        invalid: [
            {
                name: 'marks members and tags in overrides',
                filename: '/plugin/src/sw-sales-channel-detail-base/sw-sales-channel-detail-base.html.twig',
                code: '<template>\n    <sw-agentic-commerce-tracking-config v-if="isAgenticCommerce" />\n</template>',
                output: ['<template>', `    ${twigTodo(TRACKING)}`, '    <sw-agentic-commerce-tracking-config v-if="isAgenticCommerce" />', '</template>'].join('\n'),
                errors: [{ message: TRACKING }, { message: member('isAgenticCommerce') }],
            },
        ],
    });
});

describe("no-axios-cancel-token", () => {
    const { RuleTester } = require('eslint');
    const rule = require('./upgrade-6-8-todo-rules')['no-axios-cancel-token'];
    const data = require('./upgrade-6-8-todo-data')['no-axios-cancel-token'];

    const CANCEL = data.cancelTokenMessage;
    const IS_CANCEL = data.isCancelMessage;
    const V0 = data.useAxiosV0Message;
    const todo = (text) => `// TODO Codemod(6.8, axios-v1): ${text}`;

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('no-axios-cancel-token', rule, {
        valid: [
            {
                name: 'ignores AbortController and the facade',
                code: [
                    'const controller = new AbortController();',
                    "this.httpClient.get('/_action/foo', { signal: controller.signal });",
                    'if (this.httpClient.isCancel(error)) {}',
                ].join('\n'),
            },
            { name: 'ignores useAxiosV1: true', code: "httpClient.request({ url: '/foo', useAxiosV1: true });" },
            { name: 'ignores the public interceptors and defaults', code: 'httpClient.interceptors.request.use(handler);\nhttpClient.defaults.headers.common.foo = 1;' },
            { name: 'ignores the CancelToken argument of messageQueueService.consume(), which 6.8 keeps', code: "this.messageQueueService.consume('async', token);" },
            { name: 'ignores other imports from axios', code: "import Axios, { AxiosError } from 'axios';" },
            { name: 'ignores isCancel of other objects', code: 'utils.isCancel(error);' },
        ],
        invalid: [
            {
                name: 'marks CancelToken and the cancelToken option',
                code: [
                    'const source = this.httpClient.CancelToken.source();',
                    "this.httpClient.get('/_action/foo', {",
                    '    cancelToken: source.token,',
                    '});',
                    'const token = new Axios.CancelToken((cancel) => {});',
                    'const { CancelToken } = Axios;',
                ].join('\n'),
                output: [
                    todo(CANCEL),
                    'const source = this.httpClient.CancelToken.source();',
                    "this.httpClient.get('/_action/foo', {",
                    `    ${todo(CANCEL)}`,
                    '    cancelToken: source.token,',
                    '});',
                    todo(CANCEL),
                    'const token = new Axios.CancelToken((cancel) => {});',
                    todo(CANCEL),
                    'const { CancelToken } = Axios;',
                ].join('\n'),
                errors: [{ message: CANCEL }, { message: CANCEL }, { message: CANCEL }, { message: CANCEL }],
            },
            {
                name: 'marks imports and isCancel of axios',
                code: [
                    "import { CancelToken } from 'src/core/factory/http.factory';",
                    "import axios, { isCancel } from 'axios';",
                    'if (axios.isCancel(error)) {}',
                ].join('\n'),
                output: [
                    todo(CANCEL),
                    "import { CancelToken } from 'src/core/factory/http.factory';",
                    todo(IS_CANCEL),
                    "import axios, { isCancel } from 'axios';",
                    todo(IS_CANCEL),
                    'if (axios.isCancel(error)) {}',
                ].join('\n'),
                errors: [{ message: CANCEL }, { message: IS_CANCEL }, { message: IS_CANCEL }],
            },
            {
                name: 'marks useAxiosV1: false and the internal client fields',
                code: [
                    "httpClient.request({ url: '/foo', useAxiosV1: false });",
                    'httpClient.interceptorsV0.request.use(handler);',
                    'const client = this.httpClient.axiosV1;',
                ].join('\n'),
                output: [
                    todo(V0),
                    "httpClient.request({ url: '/foo', useAxiosV1: false });",
                    todo(data.internalFieldMessage('interceptorsV0')),
                    'httpClient.interceptorsV0.request.use(handler);',
                    todo(data.internalFieldMessage('axiosV1')),
                    'const client = this.httpClient.axiosV1;',
                ].join('\n'),
                errors: [{ message: V0 }, { message: data.internalFieldMessage('interceptorsV0') }, { message: data.internalFieldMessage('axiosV1') }],
            },
        ],
    });

    new RuleTester({ languageOptions: { parser: require('@typescript-eslint/parser'), ecmaVersion: 2022, sourceType: 'module' } }).run(
        'no-axios-cancel-token (TypeScript)',
        rule,
        {
            valid: [{ name: 'ignores other axios types', code: "import type { AxiosResponse } from 'axios';" }],
            invalid: [
                {
                    name: 'marks type imports of CancelToken',
                    code: "import type { CancelToken } from 'axios';",
                    output: [todo(CANCEL), "import type { CancelToken } from 'axios';"].join('\n'),
                    errors: [{ message: CANCEL }],
                },
            ],
        },
    );
});

describe("no-custom-field-set-loaders", () => {
    const { RuleTester } = require('eslint');
    const rule = require('./upgrade-6-8-todo-rules')['no-custom-field-set-loaders'];
    const data = require('./upgrade-6-8-todo-data')['no-custom-field-set-loaders'];

    const message = (component, name) => data.members.find((entry) => entry.component === component && entry.name === name).message;
    const scriptTodo = (text) => `// TODO Codemod(6.8, custom-field-set-loaders): ${text}`;

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('no-custom-field-set-loaders', rule, {
        valid: [
            { name: 'ignores components that keep the computeds', code: "Component.override('sw-settings-custom-field-set-detail', { computed: { customFieldSetRepository() { return this.customFieldSetRepository; } } });" },
            { name: 'ignores generic names without a target', code: 'this.customFieldSetRepository.search(this.customFieldSetCriteria);' },
            { name: 'ignores the new customFieldRepository of sw-product-stream-detail', code: "Component.override('sw-product-stream-detail', { computed: { customFieldRepository() {} } });" },
        ],
        invalid: [
            {
                name: 'marks the computeds with the entity name of the component',
                code: [
                    "Component.override('sw-manufacturer-detail', {",
                    '    computed: {',
                    '        customFieldSetCriteria() {',
                    "            return this.$super('customFieldSetCriteria');",
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                output: [
                    "Component.override('sw-manufacturer-detail', {",
                    '    computed: {',
                    `        ${scriptTodo(message('sw-manufacturer-detail', 'customFieldSetCriteria'))}`,
                    '        customFieldSetCriteria() {',
                    "            return this.$super('customFieldSetCriteria');",
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                errors: [{ message: message('sw-manufacturer-detail', 'customFieldSetCriteria') }],
            },
            {
                name: 'marks the misnamed customFieldRepository of sw-sales-channel-detail',
                code: "Component.override('sw-sales-channel-detail', { methods: { a() { return this.customFieldRepository; } } });",
                output: [scriptTodo(message('sw-sales-channel-detail', 'customFieldRepository')), "Component.override('sw-sales-channel-detail', { methods: { a() { return this.customFieldRepository; } } });"].join('\n'),
                errors: [{ message: message('sw-sales-channel-detail', 'customFieldRepository') }],
            },
            {
                name: 'marks customFieldSetLandingPageCriteria without a known target',
                code: 'const criteria = this.customFieldSetLandingPageCriteria;',
                output: [scriptTodo(message('sw-category-detail', 'customFieldSetLandingPageCriteria')), 'const criteria = this.customFieldSetLandingPageCriteria;'].join('\n'),
                errors: [{ message: message('sw-category-detail', 'customFieldSetLandingPageCriteria') }],
            },
        ],
    });
});

describe("no-flag-gated-behaviour", () => {
    const { RuleTester } = require('eslint');
    const rule = require('./upgrade-6-8-todo-rules')['no-flag-gated-behaviour'];
    const data = require('./upgrade-6-8-todo-data')['no-flag-gated-behaviour'];

    const declaration = (component, name) => data.declarations.find((entry) => entry.component === component && entry.name === name).message;
    const ENCODE = data.encodeThumbnailUrl.message;
    const SEND = data.sendMailTemplate.message;
    const scriptTodo = (text) => `// TODO Codemod(6.8, flag-gated-behaviour): ${text}`;

    /** Each `[line, message]` pair: a line of the code, which the rule marks with `message` above it. */
    const invalidScript = (name, ...pairs) => ({
        name,
        code: pairs.map(([line]) => line).join('\n'),
        output: pairs.flatMap(([line, message]) => [scriptTodo(message), line]).join('\n'),
        errors: pairs.map(([, message]) => ({ message })),
    });

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('no-flag-gated-behaviour', rule, {
        valid: [
            { name: 'ignores reads of the sorting', code: "Component.override('sw-media-library', { methods: { a() { return this.sorting.sortBy; } } });" },
            {
                name: 'ignores a sorting the override sets itself, which the new default does not affect',
                code: [
                    "Component.override('sw-media-library', { data() { return { sorting: { sortBy: 'fileName' } }; } });",
                    "Component.override('sw-media-display-options', { props: { sorting: { type: Object, default: () => ({}) } } });",
                ].join('\n'),
            },
            { name: 'ignores encodeURI of other values', code: 'const url = encodeURI(this.media.url);\nconst path = encodeURI(thumbnailPath);' },
            { name: 'ignores sendMailTemplate with templateData', code: 'this.mailService.sendMailTemplate(mail, name, template, media, salesChannelId, false, [], { order });' },
            { name: 'ignores sendMailTemplate with spread arguments', code: 'this.mailService.sendMailTemplate(...args);' },
            { name: 'ignores sendMailTemplate of other services', code: 'this.acmeMailer.sendMailTemplate(mail, name, template);' },
        ],
        invalid: [
            invalidScript('marks overrides of the media library criteria', [
                "Component.override('sw-media-library', { computed: { nextMediaCriteria() { return this.$super('nextMediaCriteria'); } } });",
                declaration('sw-media-library', 'nextMediaCriteria'),
            ]),
            invalidScript('marks overrides of buildSourceSet', [
                "Component.override('sw-media-preview-v2', { methods: { buildSourceSet(media) { return ''; } } });",
                declaration('sw-media-preview-v2', 'buildSourceSet'),
            ]),
            invalidScript('marks overrides of onMailTemplateChange', [
                "Component.override('sw-order-send-document-modal', { methods: { onMailTemplateChange(id, template) {} } });",
                declaration('sw-order-send-document-modal', 'onMailTemplateChange'),
            ]),
            invalidScript(
                'marks encodeURI of thumbnail URLs, also nested',
                ['const url = encodeURI(thumbnail.url);', ENCODE],
                ['const first = window.encodeURI(media.thumbnails[0].url);', ENCODE],
            ),
            invalidScript(
                'marks sendMailTemplate with missing, null or undefined templateData',
                ['await this.mailService.sendMailTemplate(recipient, name, mailTemplate, media, salesChannelId);', SEND],
                ["Shopware.Service('mailService').sendMailTemplate(mail, name, template, media, salesChannelId, false, [], null, typeId);", SEND],
                ['this.mailService.sendMailTemplate(mail, name, template, media, salesChannelId, false, [], undefined);', SEND],
            ),
        ],
    });
});

describe("no-legacy-rule-conditions", () => {
    const { RuleTester } = require('eslint');
    const rule = require('./upgrade-6-8-todo-rules')['no-legacy-rule-conditions'];
    const data = require('./upgrade-6-8-todo-data')['no-legacy-rule-conditions'];

    const PURCHASE_PRICE = data.components['sw-condition-line-item-purchase-price'];
    const IN_CATEGORY = data.components['sw-condition-line-item-in-category'];
    const IS_NET = data.components['sw-condition-is-net-select'];
    const scriptTodo = (text) => `// TODO Codemod(6.8, rule-condition-components): ${text}`;
    const twigTodo = (text) => `{# TODO Codemod(6.8, rule-condition-components): ${text} #}`;

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('no-legacy-rule-conditions (script)', rule, {
        valid: [
            { name: 'ignores the generic components', code: "Component.extend('acme-condition', 'sw-condition-generic-line-item', {});" },
            { name: 'ignores other component values', code: "ruleConditionDataProviderService.addCondition('acme', { component: 'sw-condition-generic' });" },
        ],
        invalid: [
            {
                name: 'marks extensions and overrides',
                code: [
                    "Shopware.Component.extend('acme-purchase-price', 'sw-condition-line-item-purchase-price', {});",
                    "Component.override('sw-condition-line-item-in-category', {});",
                ].join('\n'),
                output: [
                    scriptTodo(PURCHASE_PRICE),
                    "Shopware.Component.extend('acme-purchase-price', 'sw-condition-line-item-purchase-price', {});",
                    scriptTodo(IN_CATEGORY),
                    "Component.override('sw-condition-line-item-in-category', {});",
                ].join('\n'),
                errors: [{ message: PURCHASE_PRICE }, { message: IN_CATEGORY }],
            },
            {
                name: 'marks the component of a registered condition',
                code: [
                    "ruleConditionDataProviderService.addCondition('acmeLineItemNet', {",
                    "    component: 'sw-condition-is-net-select',",
                    "    label: 'acme.condition',",
                    '});',
                ].join('\n'),
                output: [
                    "ruleConditionDataProviderService.addCondition('acmeLineItemNet', {",
                    `    ${scriptTodo(IS_NET)}`,
                    "    component: 'sw-condition-is-net-select',",
                    "    label: 'acme.condition',",
                    '});',
                ].join('\n'),
                errors: [{ message: IS_NET }],
            },
        ],
    });

    new RuleTester({ languageOptions: { parser: require('vue-eslint-parser'), ecmaVersion: 2022 } }).run('no-legacy-rule-conditions (template)', rule, {
        valid: [],
        invalid: [
            {
                name: 'marks the tags',
                filename: '/plugin/src/acme-condition/acme-condition.html.twig',
                code: '<template>\n    <sw-condition-is-net-select v-bind="{ operators, condition }" />\n</template>',
                output: ['<template>', `    ${twigTodo(IS_NET)}`, '    <sw-condition-is-net-select v-bind="{ operators, condition }" />', '</template>'].join('\n'),
                errors: [{ message: IS_NET }],
            },
        ],
    });
});

describe("no-media-grid-outside-click", () => {
    const { RuleTester } = require('eslint');
    const rule = require('./upgrade-6-8-todo-rules')['no-media-grid-outside-click'];
    const data = require('./upgrade-6-8-todo-data')['no-media-grid-outside-click'];

    const EVENT = data.events[0].message;
    const member = (name) => data.members.find((entry) => entry.name === name).message;
    const scriptTodo = (text) => `// TODO Codemod(6.8, media-grid-deselect): ${text}`;
    const twigTodo = (text) => `{# TODO Codemod(6.8, media-grid-deselect): ${text} #}`;

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('no-media-grid-outside-click (script)', rule, {
        valid: [
            { name: 'ignores createdComponent of other components', code: "Component.override('sw-media-library', { methods: { createdComponent() {} } });" },
            { name: 'ignores the sidebar event', code: "this.$emit('media-item-selection-clear');" },
        ],
        invalid: [
            {
                name: 'marks the members inside overrides of sw-media-grid',
                code: [
                    "Component.override('sw-media-grid', {",
                    '    computed: {',
                    '        nonDeselectingComponents() {',
                    "            return [...this.$super('nonDeselectingComponents'), 'acme-panel'];",
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                output: [
                    "Component.override('sw-media-grid', {",
                    '    computed: {',
                    `        ${scriptTodo(member('nonDeselectingComponents'))}`,
                    '        nonDeselectingComponents() {',
                    "            return [...this.$super('nonDeselectingComponents'), 'acme-panel'];",
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                errors: [{ message: member('nonDeselectingComponents') }],
            },
            {
                name: 'marks emits of the event',
                code: "Component.override('sw-media-grid', { methods: { a() { this.$emit('media-grid-selection-clear'); } } });",
                output: [scriptTodo(EVENT), "Component.override('sw-media-grid', { methods: { a() { this.$emit('media-grid-selection-clear'); } } });"].join('\n'),
                errors: [{ message: EVENT }],
            },
        ],
    });

    new RuleTester({ languageOptions: { parser: require('vue-eslint-parser'), ecmaVersion: 2022 } }).run('no-media-grid-outside-click (template)', rule, {
        valid: [
            {
                name: 'ignores the sidebar listener',
                filename: '/plugin/src/acme-media/acme-media.html.twig',
                code: '<template>\n    <sw-media-sidebar @media-item-selection-clear="clearSelection" />\n</template>',
            },
        ],
        invalid: [
            {
                name: 'marks the listener',
                filename: '/plugin/src/acme-media/acme-media.html.twig',
                code: '<template>\n    <sw-media-grid @media-grid-selection-clear="onClearSelection" />\n</template>',
                output: ['<template>', `    ${twigTodo(EVENT)}`, '    <sw-media-grid @media-grid-selection-clear="onClearSelection" />', '</template>'].join('\n'),
                errors: [{ message: EVENT }],
            },
        ],
    });
});

describe("no-order-detail-loading-members", () => {
    const { RuleTester } = require('eslint');
    const rule = require('./upgrade-6-8-todo-rules')['no-order-detail-loading-members'];
    const data = require('./upgrade-6-8-todo-data')['no-order-detail-loading-members'];

    const message = (component, name) => data.members.find((entry) => entry.name === name && (entry.unique || entry.component === component)).message;
    const eventMessage = (name) => data.events.find((entry) => entry.name === name).message;
    const scriptTodo = (text) => `// TODO Codemod(6.8, order-detail-store): ${text}`;
    const twigTodo = (text) => `{# TODO Codemod(6.8, order-detail-store): ${text} #}`;

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('no-order-detail-loading-members (script)', rule, {
        valid: [
            { name: 'ignores the getters of the swOrderDetail store', code: "const busy = Shopware.Store.get('swOrderDetail').isLoading || Shopware.Store.get('swOrderDetail').isEditing;" },
            { name: 'ignores isLoading of other components', code: "Component.override('sw-order-list', { computed: { isLoading() { return this.isLoading; } } });" },
            { name: 'ignores isSaveSuccessful of sw-order-detail, which stays', code: "Component.override('sw-order-detail', { computed: { isSaveSuccessful() { return this.isSaveSuccessful; } } });" },
            { name: 'ignores loading-change of other components', code: "Component.override('sw-users-permissions', { methods: { a() { this.$emit('loading-change', true); } } });" },
            { name: 'ignores the store action setLoading', code: "Shopware.Store.get('swOrderDetail').setLoading(['order', true]);" },
        ],
        invalid: [
            {
                name: 'marks an injected provide in a view override',
                code: [
                    "Shopware.Component.override('sw-order-detail-general', {",
                    "    inject: ['swOrderDetailOnLoadingChange'],",
                    '});',
                ].join('\n'),
                output: [
                    "Shopware.Component.override('sw-order-detail-general', {",
                    `    ${scriptTodo(message(null, 'swOrderDetailOnLoadingChange'))}`,
                    "    inject: ['swOrderDetailOnLoadingChange'],",
                    '});',
                ].join('\n'),
                errors: [{ message: message(null, 'swOrderDetailOnLoadingChange') }],
            },
            {
                name: 'marks generic members inside overrides of sw-order-detail',
                code: [
                    "Component.override('sw-order-detail', {",
                    '    methods: {',
                    '        onUpdateLoading(value) {',
                    '            this.isEditing = value;',
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                output: [
                    "Component.override('sw-order-detail', {",
                    '    methods: {',
                    `        ${scriptTodo(message('sw-order-detail', 'onUpdateLoading'))}`,
                    '        onUpdateLoading(value) {',
                    `            ${scriptTodo(message('sw-order-detail', 'isEditing'))}`,
                    '            this.isEditing = value;',
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                errors: [{ message: message('sw-order-detail', 'onUpdateLoading') }, { message: message('sw-order-detail', 'isEditing') }],
            },
            {
                name: 'marks the props and computeds of the views',
                code: [
                    "Component.override('sw-order-detail-details', {",
                    '    computed: {',
                    '        busy() {',
                    '            return this.isLoading',
                    '                || this.isSaveSuccessful;',
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                output: [
                    "Component.override('sw-order-detail-details', {",
                    '    computed: {',
                    '        busy() {',
                    `            ${scriptTodo(message('sw-order-detail-details', 'isLoading'))}`,
                    '            return this.isLoading',
                    `                ${scriptTodo(message('sw-order-detail-details', 'isSaveSuccessful'))}`,
                    '                || this.isSaveSuccessful;',
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                errors: [{ message: message('sw-order-detail-details', 'isLoading') }, { message: message('sw-order-detail-details', 'isSaveSuccessful') }],
            },
            {
                name: 'marks unique names anywhere',
                code: 'this.swOrderDetailOnEditingChange(true);',
                output: [scriptTodo(message(null, 'swOrderDetailOnEditingChange')), 'this.swOrderDetailOnEditingChange(true);'].join('\n'),
                errors: [{ message: message(null, 'swOrderDetailOnEditingChange') }],
            },
            {
                name: 'marks events emitted to sw-order-detail from its views',
                code: "Component.override('sw-order-detail-general', { methods: { a() { this.$emit('loading-change', true); } } });",
                output: [scriptTodo(eventMessage('loading-change')), "Component.override('sw-order-detail-general', { methods: { a() { this.$emit('loading-change', true); } } });"].join('\n'),
                errors: [{ message: eventMessage('loading-change') }],
            },
        ],
    });

    new RuleTester({ languageOptions: { parser: require('vue-eslint-parser'), ecmaVersion: 2022 } }).run('no-order-detail-loading-members (template)', rule, {
        valid: [
            {
                name: 'ignores the router-view attributes that stay',
                filename: '/plugin/src/sw-order-detail/sw-order-detail.html.twig',
                code: '<template>\n    <router-view :is-loading="loading.order" @save-edits="onSaveEdits" />\n</template>',
            },
            {
                name: 'ignores router-view in templates of other components',
                filename: '/plugin/src/sw-users-permissions/sw-users-permissions.html.twig',
                code: '<template>\n    <router-view @loading-change="onLoading" />\n</template>',
            },
        ],
        invalid: [
            {
                name: 'marks a router-view with removed attributes in an override of sw-order-detail',
                filename: '/plugin/src/sw-order-detail/sw-order-detail.html.twig',
                code: [
                    '<template>',
                    '    <router-view',
                    '        :is-save-successful="isSaveSuccessful"',
                    '        @loading-change="acmeOnLoading"',
                    '    />',
                    '</template>',
                ].join('\n'),
                output: [
                    '<template>',
                    `    ${twigTodo(data.routerView.message)}`,
                    '    <router-view',
                    '        :is-save-successful="isSaveSuccessful"',
                    '        @loading-change="acmeOnLoading"',
                    '    />',
                    '</template>',
                ].join('\n'),
                errors: [{ message: data.routerView.message }],
            },
            {
                name: 'marks generic members in templates of the views',
                filename: '/plugin/src/sw-order-detail-general/sw-order-detail-general.html.twig',
                code: '<template>\n    <sw-order-promotion-field @loading-change="updateLoading" />\n</template>',
                output: [
                    '<template>',
                    `    ${twigTodo(message('sw-order-detail-general', 'updateLoading'))}`,
                    '    <sw-order-promotion-field @loading-change="updateLoading" />',
                    '</template>',
                ].join('\n'),
                errors: [{ message: message('sw-order-detail-general', 'updateLoading') }],
            },
        ],
    });
});

describe("no-order-detail-shipping-costs", () => {
    const { RuleTester } = require('eslint');
    const rule = require('./upgrade-6-8-todo-rules')['no-order-detail-shipping-costs'];
    const data = require('./upgrade-6-8-todo-data')['no-order-detail-shipping-costs'];

    const message = (name) => data.members.find((entry) => entry.name === name).message;
    const scriptTodo = (text) => `// TODO Codemod(6.8, order-shipping-costs): ${text}`;

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('no-order-detail-shipping-costs', rule, {
        valid: [
            {
                name: 'ignores the shipping cost members of sw-order-detail-general, which stay',
                code: "Component.override('sw-order-detail-general', { methods: { onShippingChargeEdited() { this.shippingCosts = 0; } } });",
            },
            { name: 'ignores currency in other components', code: "Component.override('sw-order-list', { computed: { currency() { return this.currency; } } });" },
            { name: 'ignores the names outside overrides', code: 'this.onShippingChargeEdited(5);' },
        ],
        invalid: [
            {
                name: 'marks the members inside overrides of sw-order-detail-details',
                code: [
                    "Component.override('sw-order-detail-details', {",
                    '    methods: {',
                    '        onShippingChargeEdited(amount) {',
                    "            this.$super('onShippingChargeEdited', amount);",
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                output: [
                    "Component.override('sw-order-detail-details', {",
                    '    methods: {',
                    `        ${scriptTodo(message('onShippingChargeEdited'))}`,
                    '        onShippingChargeEdited(amount) {',
                    "            this.$super('onShippingChargeEdited', amount);",
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                errors: [{ message: message('onShippingChargeEdited') }],
            },
        ],
    });
});

describe("no-order-promotion-toggle", () => {
    const { RuleTester } = require('eslint');
    const rule = require('./upgrade-6-8-todo-rules')['no-order-promotion-toggle'];
    const data = require('./upgrade-6-8-todo-data')['no-order-promotion-toggle'];

    const message = (name) => data.members.find((entry) => entry.name === name).message;
    const CALL = data.calls[0].message;
    const ROUTE = data.literals[0].message;
    const scriptTodo = (text) => `// TODO Codemod(6.8, order-promotion-toggle): ${text}`;

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('no-order-promotion-toggle (script)', rule, {
        valid: [
            {
                name: 'ignores toggleAutomaticPromotions of sw-order-create-details',
                code: "Component.override('sw-order-create-details', { methods: { toggleAutomaticPromotions(visibility) { this.$super('toggleAutomaticPromotions', visibility); } } });",
            },
            { name: 'ignores the call of the component method', code: 'this.toggleAutomaticPromotions(false);' },
            { name: 'ignores applyAutomaticPromotions', code: "this.orderService.applyAutomaticPromotions(orderId, versionId);\nconst route = `_action/order/${orderId}/applyAutomaticPromotions`;" },
            { name: 'ignores createdComponent of other components', code: "Component.override('sw-order-detail', { methods: { createdComponent() {} } });" },
        ],
        invalid: [
            {
                name: 'marks the service call',
                code: 'await this.orderService.toggleAutomaticPromotions(orderId, versionId, true);',
                output: [scriptTodo(CALL), 'await this.orderService.toggleAutomaticPromotions(orderId, versionId, true);'].join('\n'),
                errors: [{ message: CALL }],
            },
            {
                name: 'marks the route in string and template literals',
                code: [
                    "const a = '_action/order/abc/toggleAutomaticPromotions';",
                    'const b = `/api/_action/order/${orderId}/toggleAutomaticPromotions`;',
                ].join('\n'),
                output: [
                    scriptTodo(ROUTE),
                    "const a = '_action/order/abc/toggleAutomaticPromotions';",
                    scriptTodo(ROUTE),
                    'const b = `/api/_action/order/${orderId}/toggleAutomaticPromotions`;',
                ].join('\n'),
                errors: [{ message: ROUTE }, { message: ROUTE }],
            },
            {
                name: 'marks the members inside overrides of sw-order-promotion-field',
                code: [
                    "Component.override('sw-order-promotion-field', {",
                    '    methods: {',
                    '        async toggleAutomaticPromotions(state) {',
                    "            await this.$super('toggleAutomaticPromotions', state);",
                    '            this.emitLoadingChange(false);',
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                output: [
                    "Component.override('sw-order-promotion-field', {",
                    '    methods: {',
                    `        ${scriptTodo(message('toggleAutomaticPromotions'))}`,
                    '        async toggleAutomaticPromotions(state) {',
                    "            await this.$super('toggleAutomaticPromotions', state);",
                    `            ${scriptTodo(message('emitLoadingChange'))}`,
                    '            this.emitLoadingChange(false);',
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                errors: [{ message: message('toggleAutomaticPromotions') }, { message: message('emitLoadingChange') }],
            },
        ],
    });

    new RuleTester({ languageOptions: { parser: require('vue-eslint-parser'), ecmaVersion: 2022 } }).run('no-order-promotion-toggle (template)', rule, {
        valid: [
            {
                name: 'ignores the toggle of sw-order-create-details',
                filename: '/plugin/src/sw-order-create-details/sw-order-create-details.html.twig',
                code: '<template>\n    <mt-switch @update:model-value="toggleAutomaticPromotions" />\n</template>',
            },
        ],
        invalid: [
            {
                name: 'marks the old switch binding in overrides of sw-order-promotion-field',
                filename: '/plugin/src/sw-order-promotion-field/sw-order-promotion-field.html.twig',
                code: '<template>\n    <mt-switch v-model="disabledAutoPromotions" />\n</template>',
                output: [
                    '<template>',
                    `    {# TODO Codemod(6.8, order-promotion-toggle): ${message('disabledAutoPromotions')} #}`,
                    '    <mt-switch v-model="disabledAutoPromotions" />',
                    '</template>',
                ].join('\n'),
                errors: [{ message: message('disabledAutoPromotions') }],
            },
        ],
    });
});

describe("no-private-composition-api", () => {
    const { RuleTester } = require('eslint');
    const rule = require('./upgrade-6-8-todo-rules')['no-private-composition-api'];
    const data = require('./upgrade-6-8-todo-data')['no-private-composition-api'];

    const OVERRIDE = data.overrideMessage('sw-product-list');
    const OVERRIDE_UNKNOWN = data.overrideMessage(null);
    const IMPORT = data.imports[0].message;
    const todo = (text) => `// TODO Codemod(6.8, composition-api-private): ${text}`;

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('no-private-composition-api', rule, {
        valid: [
            { name: 'ignores Component.override without private API', code: "Shopware.Component.override('sw-product-list', { methods: {} });" },
            { name: 'ignores the public component factory', code: "const { Component } = Shopware;\nComponent.extend('acme-list', 'sw-product-list', {});" },
            { name: 'ignores own functions with the same name', code: 'function attachOverrides() {}\nattachOverrides();' },
            { name: 'ignores the other members of Shopware.Component', code: 'const { getComponentHelper } = Shopware.Component;' },
        ],
        invalid: [
            {
                name: 'marks the curried overrideComponentSetup() with the target name',
                code: [
                    "Shopware.Component.overrideComponentSetup()('sw-product-list', (previousState) => ({",
                    '    columns: previousState.columns,',
                    '}));',
                ].join('\n'),
                output: [
                    todo(OVERRIDE),
                    "Shopware.Component.overrideComponentSetup()('sw-product-list', (previousState) => ({",
                    '    columns: previousState.columns,',
                    '}));',
                ].join('\n'),
                errors: [{ message: OVERRIDE }],
            },
            {
                name: 'marks overrideComponentSetup() through a Component alias and without a literal target',
                code: ['const { Component } = Shopware;', 'Component.overrideComponentSetup()(name, setup);', 'const register = Component.overrideComponentSetup;'].join('\n'),
                output: [
                    'const { Component } = Shopware;',
                    todo(OVERRIDE_UNKNOWN),
                    'Component.overrideComponentSetup()(name, setup);',
                    todo(OVERRIDE_UNKNOWN),
                    'const register = Component.overrideComponentSetup;',
                ].join('\n'),
                errors: [{ message: OVERRIDE_UNKNOWN }, { message: OVERRIDE_UNKNOWN }],
            },
            {
                name: 'marks the other private functions',
                code: [
                    "const setup = Shopware.Component.createExtendableSetup({ name: 'acme-card', props }, () => ({ public: {} }));",
                    "Shopware.Component.attachOverrides({ name: 'acme-card', public: {} });",
                    'const exposed = Component.getExposedProps();',
                    "Shopware.Component.registerNativeExtensionTargets?.({ component: 'sw-dashboard-index' });",
                    'Shopware.Component.registerOverrideComponent(AcmeOverride);',
                    'Shopware.Component.getOverrideComponents();',
                ].join('\n'),
                output: [
                    todo(data.functions.createExtendableSetup),
                    "const setup = Shopware.Component.createExtendableSetup({ name: 'acme-card', props }, () => ({ public: {} }));",
                    todo(data.functions.attachOverrides),
                    "Shopware.Component.attachOverrides({ name: 'acme-card', public: {} });",
                    todo(data.functions.getExposedProps),
                    'const exposed = Component.getExposedProps();',
                    todo(data.functions.registerNativeExtensionTargets),
                    "Shopware.Component.registerNativeExtensionTargets?.({ component: 'sw-dashboard-index' });",
                    todo(data.functions.registerOverrideComponent),
                    'Shopware.Component.registerOverrideComponent(AcmeOverride);',
                    todo(data.functions.getOverrideComponents),
                    'Shopware.Component.getOverrideComponents();',
                ].join('\n'),
                errors: [
                    { message: data.functions.createExtendableSetup },
                    { message: data.functions.attachOverrides },
                    { message: data.functions.getExposedProps },
                    { message: data.functions.registerNativeExtensionTargets },
                    { message: data.functions.registerOverrideComponent },
                    { message: data.functions.getOverrideComponents },
                ],
            },
            {
                name: 'marks destructuring from Shopware.Component and calls through the local names',
                code: [
                    'const { overrideComponentSetup, createExtendableSetup: extendable } = Shopware.Component;',
                    "overrideComponentSetup()('sw-product-list', setup);",
                    'extendable(options, setup);',
                ].join('\n'),
                // Both destructured names share the first line; the second comment follows on the next fix pass.
                output: [
                    todo(OVERRIDE_UNKNOWN),
                    'const { overrideComponentSetup, createExtendableSetup: extendable } = Shopware.Component;',
                    todo(OVERRIDE),
                    "overrideComponentSetup()('sw-product-list', setup);",
                    todo(data.functions.createExtendableSetup),
                    'extendable(options, setup);',
                ].join('\n'),
                errors: [
                    { message: OVERRIDE_UNKNOWN },
                    { message: data.functions.createExtendableSetup },
                    { message: OVERRIDE },
                    { message: data.functions.createExtendableSetup },
                ],
            },
            {
                name: 'marks imports of the private module',
                code: [
                    "import { overrideComponentSetup } from 'src/app/adapter/composition-extension-system';",
                    "import helper from 'src/app/adapter/composition-extension-system/data-scope-helper';",
                ].join('\n'),
                output: [
                    todo(IMPORT),
                    "import { overrideComponentSetup } from 'src/app/adapter/composition-extension-system';",
                    todo(IMPORT),
                    "import helper from 'src/app/adapter/composition-extension-system/data-scope-helper';",
                ].join('\n'),
                errors: [{ message: IMPORT }, { message: IMPORT }],
            },
        ],
    });

    new RuleTester({ languageOptions: { parser: require('@typescript-eslint/parser'), ecmaVersion: 2022, sourceType: 'module' } }).run(
        'no-private-composition-api (TypeScript)',
        rule,
        {
            valid: [],
            invalid: [
                {
                    name: 'marks the typed curried form',
                    code: "Shopware.Component.overrideComponentSetup<typeof SwProductList>()('sw-product-list', setup);",
                    output: [todo(OVERRIDE), "Shopware.Component.overrideComponentSetup<typeof SwProductList>()('sw-product-list', setup);"].join('\n'),
                    errors: [{ message: OVERRIDE }],
                },
            ],
        },
    );
});

describe("no-product-advanced-mode", () => {
    const { RuleTester } = require('eslint');
    const rule = require('./upgrade-6-8-todo-rules')['no-product-advanced-mode'];
    const data = require('./upgrade-6-8-todo-data')['no-product-advanced-mode'];

    const member = (name) => data.members.find((entry) => entry.name === name).message;
    const COMPONENT = data.components['sw-product-settings-mode'];
    const LOADING = data.store.loadingMessage;
    const scriptTodo = (text) => `// TODO Codemod(6.8, product-advanced-mode): ${text}`;
    const twigTodo = (text) => `{# TODO Codemod(6.8, product-advanced-mode): ${text} #}`;

    const invalidScript = (name, code, messages) => ({
        name,
        code,
        output: [...messages.map(scriptTodo), code].join('\n'),
        errors: messages.map((message) => ({ message })),
    });

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('no-product-advanced-mode (script)', rule, {
        valid: [
            { name: 'ignores showModeSetting outside the product components', code: "Component.override('acme-form', { computed: { a() { return this.showModeSetting; } } });" },
            { name: 'ignores onChangeSetting of other components', code: "Component.override('sw-settings-search', { methods: { onChangeSetting() {} } });" },
            { name: 'ignores the modeSettings that stay', code: "const settings = Shopware.Store.get('swProductDetail').modeSettings;" },
            { name: 'ignores other loading keys', code: "Shopware.Store.get('swProductDetail').setLoading(['product', true]);\nconst busy = this.loading.product;" },
            { name: 'ignores showModeSetting of other stores', code: "const show = Shopware.Store.get('acmeStore').showModeSetting;" },
        ],
        invalid: [
            {
                name: 'marks the members of sw-product-detail',
                code: [
                    "Component.override('sw-product-detail', {",
                    '    computed: {',
                    '        getModeSettingGeneralTab() {',
                    "            return [...this.$super('getModeSettingGeneralTab'), acmeCard];",
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                output: [
                    "Component.override('sw-product-detail', {",
                    '    computed: {',
                    `        ${scriptTodo(member('getModeSettingGeneralTab'))}`,
                    '        getModeSettingGeneralTab() {',
                    "            return [...this.$super('getModeSettingGeneralTab'), acmeCard];",
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                errors: [{ message: member('getModeSettingGeneralTab') }],
            },
            invalidScript(
                'marks showModeSetting in overrides of the forms',
                "Component.override('sw-product-price-form', { computed: { a() { return this.showModeSetting; } } });",
                [member('showModeSetting')],
            ),
            invalidScript('marks the store getters', "const show = Shopware.Store.get('swProductDetail').showModeSetting;", [member('showModeSetting')]),
            invalidScript('marks unique store members on any object', 'store.advancedModeSetting = setting;', [member('advancedModeSetting')]),
            invalidScript('marks the advancedMode loading state', "Shopware.Store.get('swProductDetail').setLoading(['advancedMode', true]);", [LOADING]),
            invalidScript('marks the advancedMode loading flag', 'const busy = this.loading.advancedMode;', [LOADING]),
            invalidScript('marks the user config key', "const key = 'mode.setting.advancedModeSettings';", [data.literals[0].message]),
            invalidScript('marks the component', "Component.extend('acme-mode', 'sw-product-settings-mode', {});", [COMPONENT]),
        ],
    });

    new RuleTester({ languageOptions: { parser: require('vue-eslint-parser'), ecmaVersion: 2022 } }).run('no-product-advanced-mode (template)', rule, {
        valid: [
            {
                name: 'ignores showModeSetting in templates of other components',
                filename: '/plugin/src/acme-form/acme-form.html.twig',
                code: '<template>\n    <div v-if="showModeSetting" />\n</template>',
            },
        ],
        invalid: [
            {
                name: 'marks showModeSetting in overrides of the forms',
                filename: '/plugin/src/sw-product-deliverability-form/sw-product-deliverability-form.html.twig',
                code: '<template>\n    <div v-if="showModeSetting" />\n</template>',
                output: ['<template>', `    ${twigTodo(member('showModeSetting'))}`, '    <div v-if="showModeSetting" />', '</template>'].join('\n'),
                errors: [{ message: member('showModeSetting') }],
            },
            {
                name: 'marks the tag of sw-product-settings-mode',
                filename: '/plugin/src/acme-detail/acme-detail.html.twig',
                code: '<template>\n    <sw-product-settings-mode :mode-settings="settings" />\n</template>',
                output: ['<template>', `    ${twigTodo(COMPONENT)}`, '    <sw-product-settings-mode :mode-settings="settings" />', '</template>'].join('\n'),
                errors: [{ message: COMPONENT }],
            },
        ],
    });
});

describe("no-product-states", () => {
    const { RuleTester } = require('eslint');
    const rule = require('./upgrade-6-8-todo-rules')['no-product-states'];
    const data = require('./upgrade-6-8-todo-data')['no-product-states'];

    const member = (name) => data.members.find((entry) => entry.name === name).message;
    const literal = (value) => [...data.literals, ...data.stateValues].find((entry) => entry.value === value).message;
    const STATES = data.statesProperty.message;
    const scriptTodo = (text) => `// TODO Codemod(6.8, product-states): ${text}`;
    const twigTodo = (text) => `{# TODO Codemod(6.8, product-states): ${text} #}`;

    /** Each `[line, message]` pair: a line of the code, which the rule marks with `message` above it. */
    const invalidScript = (name, ...pairs) => ({
        name,
        code: pairs.map(([line]) => line).join('\n'),
        output: pairs.flatMap(([line, message]) => [scriptTodo(message), line]).join('\n'),
        errors: pairs.map(([, message]) => ({ message })),
    });

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('no-product-states (script)', rule, {
        valid: [
            { name: 'ignores the states of a country', code: 'const count = country.states.length + this.country.states.length;' },
            { name: 'ignores the states of a tax rule', code: 'const states = this.taxRule.data.states;' },
            {
                name: 'ignores country states inside product overrides',
                code: "Component.override('sw-product-detail-base', { computed: { a() { return this.selectedCountry.states; } } });",
            },
            { name: 'ignores the product type', code: "const digital = this.productType === 'digital' || product.type === 'digital';" },
            { name: 'ignores snippet keys that contain a state', code: "this.$t('sw-product.variations.generatedListColumnContentProductState.is-download');" },
            {
                name: 'ignores productStates that an override declares in data itself',
                code: "Component.override('sw-product-detail', { data() { return { productStates: [] }; }, methods: { a() { return this.productStates; } } });",
            },
            {
                name: 'ignores productStates of a component the extension registers itself',
                code: "Component.register('acme-product-data', { computed: { productStates() { return []; } }, methods: { a() { return this.productStates; } } });",
            },
            {
                name: 'ignores the state of a store with its own id',
                code: "Shopware.Store.register({ id: 'acmeBlogDetail', state: () => ({ creationStates: [] }) });",
            },
        ],
        invalid: [
            {
                name: 'marks productStates once per line in an override',
                code: [
                    "Shopware.Component.override('sw-product-detail-base', {",
                    '    computed: {',
                    '        isDownloadCardVisible() {',
                    "            return this.productStates.includes('is-download');",
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                output: [
                    "Shopware.Component.override('sw-product-detail-base', {",
                    '    computed: {',
                    '        isDownloadCardVisible() {',
                    `            ${scriptTodo(member('productStates'))}`,
                    "            return this.productStates.includes('is-download');",
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                errors: [{ message: member('productStates') }],
            },
            invalidScript('marks creationStates in the route query', [
                "this.$router.push({ name: 'sw.product.create', query: { creationStates: ['is-download'] } });",
                member('creationStates'),
            ]),
            invalidScript('marks the store getter', ["const states = Shopware.Store.get('swProductDetail').productStates;", member('productStates')]),
            invalidScript('marks writes on variants', ["item.productStates = ['is-download'];", member('productStates')]),
            invalidScript(
                'marks the states of products and variants',
                ["const digital = this.product.states.includes('is-download');", STATES],
                ['variant.states = [];', STATES],
            ),
            invalidScript('marks any states inside overrides of sw-product-stream components', [
                "Component.override('sw-product-stream-value', { computed: { a() { return this.actualCondition.states; } } });",
                STATES,
            ]),
            invalidScript(
                'marks the filter key and the rule condition type',
                ["this.defaultFilters.push('product-states-filter');", literal('product-states-filter')],
                ["const condition = { type: 'cartLineItemProductStates' };", literal('cartLineItemProductStates')],
            ),
            invalidScript('marks state values on their own', ["const physical = 'is-physical';", literal('is-physical')]),
            invalidScript('marks the state of a store registered as swProductDetail', [
                "Shopware.Store.register({ id: 'swProductDetail', state() { return { creationStates: [] }; } });",
                member('creationStates'),
            ]),
            invalidScript('marks a state value next to an own member', [
                "Component.register('acme-product-data', { data() { return { productStates: [] }; }, methods: { a() { return this.productStates.includes('is-download'); } } });",
                literal('is-download'),
            ]),
        ],
    });

    new RuleTester({ languageOptions: { parser: require('vue-eslint-parser'), ecmaVersion: 2022 } }).run('no-product-states (template)', rule, {
        valid: [
            {
                name: 'ignores the states of a country',
                filename: '/plugin/src/sw-settings-country/sw-settings-country.html.twig',
                code: '<template>\n    <span>{{ country.states.length }}</span>\n</template>',
            },
            {
                name: 'ignores the product type',
                filename: '/plugin/src/sw-product-detail-base/sw-product-detail-base.html.twig',
                code: "<template>\n    <div v-if=\"productType === 'digital'\" />\n</template>",
            },
        ],
        invalid: [
            {
                name: 'marks the productStates prop of sw-product-variants-overview',
                filename: '/plugin/src/acme-variants/acme-variants.html.twig',
                code: "<template>\n    <sw-product-variants-overview :product-states=\"['all']\" />\n</template>",
                output: [
                    '<template>',
                    `    ${twigTodo(member('productStates'))}`,
                    "    <sw-product-variants-overview :product-states=\"['all']\" />",
                    '</template>',
                ].join('\n'),
                errors: [{ message: member('productStates') }],
            },
            {
                name: 'marks product.states once per line',
                filename: '/plugin/src/sw-product-detail-base/sw-product-detail-base.html.twig',
                code: "<template>\n    <div v-if=\"product.states.includes('is-download')\" />\n</template>",
                output: [
                    '<template>',
                    `    ${twigTodo(STATES)}`,
                    "    <div v-if=\"product.states.includes('is-download')\" />",
                    '</template>',
                ].join('\n'),
                errors: [{ message: STATES }],
            },
            {
                name: 'marks unique names in any template',
                filename: '/plugin/src/acme-stream/acme-stream.html.twig',
                code: '<template>\n    <sw-single-select :options="productStateOptions" />\n</template>',
                output: [
                    '<template>',
                    `    ${twigTodo(member('productStateOptions'))}`,
                    '    <sw-single-select :options="productStateOptions" />',
                    '</template>',
                ].join('\n'),
                errors: [{ message: member('productStateOptions') }],
            },
        ],
    });
});

describe("no-removed-cms-helpers", () => {
    const { RuleTester } = require('eslint');
    const rule = require('./upgrade-6-8-todo-rules')['no-removed-cms-helpers'];
    const data = require('./upgrade-6-8-todo-data')['no-removed-cms-helpers'];

    const message = (name) => data.members.find((entry) => entry.name === name).message;
    const RESET = message('resetCmsPageState');
    const EXTRACT = message('extractSlotOverrides');
    const OVERRIDES = message('getCmsPageOverrides');
    const DELETE = message('deleteSpecifcKeys');
    const todo = (text) => `// TODO Codemod(6.8, cms-helpers): ${text}`;

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('no-removed-cms-helpers', rule, {
        valid: [
            {
                name: 'ignores the store action resetCmsPageState',
                code: [
                    "Shopware.Store.get('cmsPage').resetCmsPageState();",
                    'this.cmsPageState.resetCmsPageState();',
                    "Component.override('sw-cms-detail', { methods: { onReset() { this.cmsPageState.resetCmsPageState(); } } });",
                ].join('\n'),
            },
            {
                name: 'ignores resetCmsPageState inside the actions of a store',
                code: "Shopware.Store.register({ id: 'acme', actions: { reset() { this.resetCmsPageState(); }, resetCmsPageState() {} } });",
            },
            {
                name: 'ignores a method named resetCmsPageState outside sw-cms-detail',
                code: "Component.override('sw-product-detail-layout', { methods: { resetCmsPageState() {} } });",
            },
            { name: 'ignores the replacement', code: "Component.override('sw-cms-detail', { methods: { resetRelatedStores() { this.$super('resetRelatedStores'); } } });" },
            {
                name: 'ignores copies of the helpers in a component the extension registers itself',
                code: [
                    "Shopware.Component.register('acme-layout-card', {",
                    '    methods: {',
                    '        saveCmsConfig() {',
                    '            const pageOverrides = this.getCmsPageOverrides();',
                    '            this.resetCmsPageState();',
                    '        },',
                    '        getCmsPageOverrides() {',
                    '            this.deleteSpecifcKeys([]);',
                    '        },',
                    '        deleteSpecifcKeys() {},',
                    '        resetCmsPageState() {},',
                    '    },',
                    '});',
                ].join('\n'),
            },
        ],
        invalid: [
            {
                name: 'marks resetCmsPageState in overrides of sw-cms-detail, without a second TODO for its $super call',
                code: [
                    "Component.override('sw-cms-detail', {",
                    '    methods: {',
                    '        resetCmsPageState() {',
                    "            this.$super('resetCmsPageState');",
                    '        },',
                    '        onSave() {',
                    '            this.resetCmsPageState();',
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                output: [
                    "Component.override('sw-cms-detail', {",
                    '    methods: {',
                    `        ${todo(RESET)}`,
                    '        resetCmsPageState() {',
                    "            this.$super('resetCmsPageState');",
                    '        },',
                    '        onSave() {',
                    `            ${todo(RESET)}`,
                    '            this.resetCmsPageState();',
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                errors: [{ message: RESET }, { message: RESET }],
            },
            {
                name: 'marks resetCmsPageState in extensions of sw-cms-create and this calls anywhere',
                code: [
                    "Component.extend('acme-cms-create', 'sw-cms-create', { methods: { resetCmsPageState() {} } });",
                    'export default { methods: { onLeave() { this.resetCmsPageState(); } } };',
                ].join('\n'),
                output: [
                    todo(RESET),
                    "Component.extend('acme-cms-create', 'sw-cms-create', { methods: { resetCmsPageState() {} } });",
                    todo(RESET),
                    'export default { methods: { onLeave() { this.resetCmsPageState(); } } };',
                ].join('\n'),
                errors: [{ message: RESET }, { message: RESET }],
            },
            {
                name: 'marks $super calls of the helpers from other methods',
                code: "Component.override('sw-cms-detail', { methods: { onSave() { this.$super('resetCmsPageState'); } } });",
                output: [todo(RESET), "Component.override('sw-cms-detail', { methods: { onSave() { this.$super('resetCmsPageState'); } } });"].join('\n'),
                errors: [{ message: RESET }],
            },
            {
                name: 'marks the unique helpers in any override and as this calls',
                code: [
                    "Component.override('sw-category-detail', {",
                    '    methods: {',
                    '        extractSlotOverrides(origin, changes) {',
                    "            return this.$super('extractSlotOverrides', origin, changes);",
                    '        },',
                    '        getCmsPageOverrides() {',
                    '            this.deleteSpecifcKeys(this.cmsPage.sections);',
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                output: [
                    "Component.override('sw-category-detail', {",
                    '    methods: {',
                    `        ${todo(EXTRACT)}`,
                    '        extractSlotOverrides(origin, changes) {',
                    "            return this.$super('extractSlotOverrides', origin, changes);",
                    '        },',
                    `        ${todo(OVERRIDES)}`,
                    '        getCmsPageOverrides() {',
                    `            ${todo(DELETE)}`,
                    '            this.deleteSpecifcKeys(this.cmsPage.sections);',
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                errors: [{ message: EXTRACT }, { message: OVERRIDES }, { message: DELETE }],
            },
            {
                name: 'marks $super of a helper when the target is unknown',
                code: "export default { methods: { resetCmsPageState() { this.$super('resetCmsPageState'); } } };",
                output: [todo(RESET), "export default { methods: { resetCmsPageState() { this.$super('resetCmsPageState'); } } };"].join('\n'),
                errors: [{ message: RESET }],
            },
        ],
    });
});

describe("no-removed-mail-template-api", () => {
    const { RuleTester } = require('eslint');
    const rule = require('./upgrade-6-8-todo-rules')['no-removed-mail-template-api'];
    const data = require('./upgrade-6-8-todo-data')['no-removed-mail-template-api'];

    const TEST_MAIL = data.calls[0].message;
    const BUILD = data.calls[1].message;
    const VALIDATE = data.literals[1].message;
    const member = (name) => data.members.find((entry) => entry.name === name).message;
    const SEARCH_TERM = member('searchTerm');
    const todo = (text) => `// TODO Codemod(6.8, mail-template-api): ${text}`;

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('no-removed-mail-template-api (script)', rule, {
        valid: [
            {
                name: 'ignores the remaining mail service methods',
                code: 'this.mailService.sendMailTemplate(a, b, c);\nthis.mailService.previewMailTemplate(id);\nthis.mailService.simulateMailTemplate(parts, event);',
            },
            { name: 'ignores the preview route', code: "const url = '/_action/mail-template/preview';" },
            {
                name: 'ignores the members outside sw-mail-template-detail',
                code: "Component.override('sw-flow-mail-send-modal', { computed: { hasTemplateData() { return this.replaceContent(''); } } });",
            },
            {
                name: 'ignores searchTerm outside the mail template lists',
                code: "Component.override('sw-product-list', { props: { searchTerm: String }, watch: { searchTerm() {} } });",
            },
            {
                name: 'ignores other kinds of searchTerm in the lists',
                code: "Component.override('sw-mail-template-list', { data() { return { searchTerm: '' }; } });",
            },
        ],
        invalid: [
            {
                name: 'marks the removed service methods',
                code: [
                    'await this.mailService.testMailTemplate(mail, template, media, salesChannelId, typeId, templateId);',
                    "Shopware.Service('mailService').buildRenderPreview(type, template);",
                ].join('\n'),
                output: [
                    todo(TEST_MAIL),
                    'await this.mailService.testMailTemplate(mail, template, media, salesChannelId, typeId, templateId);',
                    todo(BUILD),
                    "Shopware.Service('mailService').buildRenderPreview(type, template);",
                ].join('\n'),
                errors: [{ message: TEST_MAIL }, { message: BUILD }],
            },
            {
                name: 'marks the removed routes',
                code: "httpClient.post('/_action/mail-template/build', payload);\nhttpClient.post('/api/_action/mail-template/validate', payload);",
                output: [
                    todo(BUILD),
                    "httpClient.post('/_action/mail-template/build', payload);",
                    todo(VALIDATE),
                    "httpClient.post('/api/_action/mail-template/validate', payload);",
                ].join('\n'),
                errors: [{ message: BUILD }, { message: VALIDATE }],
            },
            {
                name: 'marks the removed members in overrides of sw-mail-template-detail',
                code: [
                    "Component.override('sw-mail-template-detail', {",
                    '    computed: {',
                    '        hasTemplateData() {',
                    '            return false;',
                    '        },',
                    '    },',
                    '    methods: {',
                    '        mailPreviewContent() {',
                    "            return this.replaceContent('');",
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                output: [
                    "Component.override('sw-mail-template-detail', {",
                    '    computed: {',
                    `        ${todo(member('hasTemplateData'))}`,
                    '        hasTemplateData() {',
                    '            return false;',
                    '        },',
                    '    },',
                    '    methods: {',
                    `        ${todo(member('mailPreviewContent'))}`,
                    '        mailPreviewContent() {',
                    `            ${todo(member('replaceContent'))}`,
                    "            return this.replaceContent('');",
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                errors: [{ message: member('hasTemplateData') }, { message: member('mailPreviewContent') }, { message: member('replaceContent') }],
            },
            {
                name: 'marks the searchTerm prop and watcher in overrides of the lists',
                code: [
                    "Component.override('sw-mail-header-footer-list', {",
                    '    props: { searchTerm: String },',
                    '    watch: { searchTerm() { this.getList(); } },',
                    '});',
                ].join('\n'),
                output: [
                    "Component.override('sw-mail-header-footer-list', {",
                    `    ${todo(SEARCH_TERM)}`,
                    '    props: { searchTerm: String },',
                    `    ${todo(SEARCH_TERM)}`,
                    '    watch: { searchTerm() { this.getList(); } },',
                    '});',
                ].join('\n'),
                errors: [{ message: SEARCH_TERM }, { message: SEARCH_TERM }],
            },
        ],
    });

    new RuleTester({ languageOptions: { parser: require('vue-eslint-parser'), ecmaVersion: 2022 } }).run('no-removed-mail-template-api (template)', rule, {
        valid: [
            {
                name: 'ignores the members in templates of other components',
                filename: '/plugin/src/acme-mail/acme-mail.html.twig',
                code: '<template>\n    <div v-if="hasTemplateData" />\n</template>',
            },
            {
                name: 'ignores search-term on other components',
                filename: '/plugin/src/acme-list/acme-list.html.twig',
                code: '<template>\n    <sw-product-list :search-term="term" />\n</template>',
            },
        ],
        invalid: [
            {
                name: 'marks the members in templates that override sw-mail-template-detail',
                filename: '/plugin/src/sw-mail-template-detail/sw-mail-template-detail.html.twig',
                code: '<template>\n    <div v-if="hasTemplateData" />\n</template>',
                output: [
                    '<template>',
                    `    {# TODO Codemod(6.8, mail-template-api): ${member('hasTemplateData')} #}`,
                    '    <div v-if="hasTemplateData" />',
                    '</template>',
                ].join('\n'),
                errors: [{ message: member('hasTemplateData') }],
            },
            {
                name: 'marks search-term on the list tags',
                filename: '/plugin/src/sw-mail-template-index/sw-mail-template-index.html.twig',
                code: '<template>\n    <sw-mail-template-list :search-term="term" />\n    <sw-mail-header-footer-list search-term="footer" />\n</template>',
                output: [
                    '<template>',
                    `    {# TODO Codemod(6.8, mail-template-api): ${data.searchTermAttributeMessage} #}`,
                    '    <sw-mail-template-list :search-term="term" />',
                    `    {# TODO Codemod(6.8, mail-template-api): ${data.searchTermAttributeMessage} #}`,
                    '    <sw-mail-header-footer-list search-term="footer" />',
                    '</template>',
                ].join('\n'),
                errors: [{ message: data.searchTermAttributeMessage }, { message: data.searchTermAttributeMessage }],
            },
        ],
    });
});

describe("no-removed-module-members", () => {
    const { RuleTester } = require('eslint');
    const rule = require('./upgrade-6-8-todo-rules')['no-removed-module-members'];
    const data = require('./upgrade-6-8-todo-data')['no-removed-module-members'];

    const message = (name, component) => data.members.find((entry) => entry.name === name && (!component || [entry.component].flat().includes(component))).message;
    const scriptTodo = (text) => `// TODO Codemod(6.8, settings-product-promotion-members): ${text}`;
    const twigTodo = (text) => `{# TODO Codemod(6.8, settings-product-promotion-members): ${text} #}`;

    const invalidScript = (name, code, messages) => ({
        name,
        code,
        output: [...messages.map(scriptTodo), code].join('\n'),
        errors: messages.map((text) => ({ message: text })),
    });

    describe('no-removed-module-members data', () => {
        it('scopes generic names to their component', () => {
            const generic = ['isLoading', 'ruleFilter', 'ruleCriteria', 'repository', 'getUserConfig', 'isSaveSuccessful', 'countryRepository'];

            expect(data.members.filter((entry) => generic.includes(entry.name)).every((entry) => !entry.unique && entry.component)).toBe(true);
        });
    });

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('no-removed-module-members (script)', rule, {
        valid: [
            { name: 'ignores generic names outside the target', code: "Component.override('sw-product-list', { computed: { isLoading() { return this.isLoading; } } });" },
            { name: 'ignores ruleFilter of other components', code: "Component.override('sw-settings-tax-provider-detail', { computed: { ruleFilter() { return this.ruleFilter; } } });" },
            {
                name: 'ignores sortBy of sw-settings-document-list, which the listing mixin keeps',
                code: "Component.override('sw-settings-document-list', { data() { return { sortBy: 'name' }; }, computed: { acmeSortLabel() { return this.sortBy; } } });",
            },
            { name: 'ignores the replacements', code: 'this.buildSelectedSalesChannelsCollection();\nconst criteria = this.ruleFilterCriteria;' },
        ],
        invalid: [
            {
                name: 'marks generic members in overrides of their component',
                code: [
                    "Component.override('sw-settings-customer-group-detail', {",
                    '    methods: {',
                    '        getSeoUrl(seoUrl) {',
                    "            return this.$super('getSeoUrl', seoUrl);",
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                output: [
                    "Component.override('sw-settings-customer-group-detail', {",
                    '    methods: {',
                    `        ${scriptTodo(message('getSeoUrl'))}`,
                    '        getSeoUrl(seoUrl) {',
                    "            return this.$super('getSeoUrl', seoUrl);",
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                errors: [{ message: message('getSeoUrl') }],
            },
            invalidScript(
                'marks isLoading of sw-product-packaging-form',
                "Component.override('sw-product-packaging-form', { methods: { a() { return this.isLoading; } } });",
                [message('isLoading')],
            ),
            invalidScript(
                'marks the duplicated rule criteria of the promotion components',
                "Component.override('sw-promotion-v2-settings-trigger', { computed: { ruleCriteria() { return null; } } });",
                [message('ruleCriteria')],
            ),
            invalidScript('marks distinctive names anywhere', 'const criteria = this.shippingRuleFilterCriteria;', [message('shippingRuleFilterCriteria')]),
            invalidScript('marks the rename banner user config key', "userConfigService.search(['settings.hideRenameBanner']);", [data.literals[0].message]),
            invalidScript(
                'marks removed components',
                "Component.override('sw-promotion-v2-empty-state-hero', {});",
                [data.components['sw-promotion-v2-empty-state-hero']],
            ),
        ],
    });

    new RuleTester({ languageOptions: { parser: require('vue-eslint-parser'), ecmaVersion: 2022 } }).run('no-removed-module-members (template)', rule, {
        valid: [
            {
                name: 'ignores generic names in templates of other components',
                filename: '/plugin/src/acme-list/acme-list.html.twig',
                code: '<template>\n    <sw-select-rule-create :rule-filter="ruleFilter" />\n</template>',
            },
        ],
        invalid: [
            {
                name: 'marks the rule criteria in overrides of the promotion components',
                filename: '/plugin/src/sw-promotion-v2-cart-condition-form/sw-promotion-v2-cart-condition-form.html.twig',
                code: '<template>\n    <sw-select-rule-create :rule-filter="ruleFilter" />\n</template>',
                output: ['<template>', `    ${twigTodo(message('ruleFilter'))}`, '    <sw-select-rule-create :rule-filter="ruleFilter" />', '</template>'].join('\n'),
                errors: [{ message: message('ruleFilter') }],
            },
            {
                name: 'marks the services banner tag',
                filename: '/plugin/src/acme-dashboard/acme-dashboard.html.twig',
                code: '<template>\n    <sw-settings-services-dashboard-banner />\n</template>',
                output: [
                    '<template>',
                    `    ${twigTodo(data.components['sw-settings-services-dashboard-banner'])}`,
                    '    <sw-settings-services-dashboard-banner />',
                    '</template>',
                ].join('\n'),
                errors: [{ message: data.components['sw-settings-services-dashboard-banner'] }],
            },
        ],
    });
});

describe("no-removed-service-methods", () => {
    const { RuleTester } = require('eslint');
    const rule = require('./upgrade-6-8-todo-rules')['no-removed-service-methods'];
    const data = require('./upgrade-6-8-todo-data')['no-removed-service-methods'];

    const message = (method) => data.calls.find((call) => call.method === method).message;
    const UPDATE_ADMIN = message('updateAdmin');
    const EMAIL = message('email');
    const PREVIEW = message('previewPattern');
    const todo = (text) => `// TODO Codemod(6.8, service-calls): ${text}`;

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('no-removed-service-methods', rule, {
        valid: [
            { name: 'ignores the replacements', code: "await Shopware.Service('validationApiService').validateEmailAddress(mail);" },
            { name: 'ignores other number range methods', code: 'this.numberRangeService.previewPatternByNumberRangeId(id, pattern, 1);' },
            { name: 'ignores other integration methods', code: 'this.integrationService.generateKey();' },
            { name: 'ignores email() of other services', code: 'this.mailValidator.email(mail);' },
            { name: 'ignores other imports of the validation service', code: "import { required } from 'src/core/service/validation.service';" },
            { name: 'ignores email imports from elsewhere', code: "import { email } from './my-validators';" },
        ],
        invalid: [
            {
                name: 'marks this.<service> calls',
                code: [
                    'async function save() {',
                    '    await this.integrationService.updateAdmin(this.integration.id, true);',
                    '    if (!this.validationService.email(this.mail)) {',
                    '        return;',
                    '    }',
                    "    this.numberRangeService.previewPattern('order', pattern, 1);",
                    '}',
                ].join('\n'),
                output: [
                    'async function save() {',
                    `    ${todo(UPDATE_ADMIN)}`,
                    '    await this.integrationService.updateAdmin(this.integration.id, true);',
                    `    ${todo(EMAIL)}`,
                    '    if (!this.validationService.email(this.mail)) {',
                    '        return;',
                    '    }',
                    `    ${todo(PREVIEW)}`,
                    "    this.numberRangeService.previewPattern('order', pattern, 1);",
                    '}',
                ].join('\n'),
                errors: [{ message: UPDATE_ADMIN }, { message: EMAIL }, { message: PREVIEW }],
            },
            {
                name: 'marks a direct import of email()',
                code: "import { email, required } from 'src/core/service/validation.service';",
                output: [todo(EMAIL), "import { email, required } from 'src/core/service/validation.service';"].join('\n'),
                errors: [{ message: EMAIL }],
            },
        ],
    });
});

describe("no-sw-text-editor", () => {
    const { RuleTester } = require('eslint');
    const rule = require('./upgrade-6-8-todo-rules')['no-sw-text-editor'];
    const components = require('./upgrade-6-8-todo-data')['no-sw-text-editor'].components;

    const EDITOR = components['sw-text-editor'];
    const TOOLBAR = components['sw-text-editor-toolbar'];
    const LINK_MENU = components['sw-text-editor-link-menu'];

    const scriptTodo = (message) => `// TODO Codemod(6.8, sw-text-editor): ${message}`;
    const twigTodo = (message) => `{# TODO Codemod(6.8, sw-text-editor): ${message} #}`;

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('no-sw-text-editor (script)', rule, {
        valid: [
            { name: 'ignores mt-text-editor', code: "Component.override('mt-text-editor', {});" },
            { name: 'ignores other components', code: "Component.override('sw-text-field', {});" },
        ],
        invalid: [
            {
                name: 'marks overrides and extensions',
                code: [
                    "Component.override('sw-text-editor', {});",
                    "Shopware.Component.extend('acme-link-menu', 'sw-text-editor-link-menu', {});",
                ].join('\n'),
                output: [
                    scriptTodo(EDITOR),
                    "Component.override('sw-text-editor', {});",
                    scriptTodo(LINK_MENU),
                    "Shopware.Component.extend('acme-link-menu', 'sw-text-editor-link-menu', {});",
                ].join('\n'),
                errors: [{ message: EDITOR }, { message: LINK_MENU }],
            },
        ],
    });

    new RuleTester({ languageOptions: { parser: require('vue-eslint-parser'), ecmaVersion: 2022 } }).run('no-sw-text-editor (template)', rule, {
        valid: [
            {
                name: 'ignores mt-text-editor',
                filename: 'test.html.twig',
                code: '<template>\n    <mt-text-editor v-model="item.text" />\n</template>',
            },
        ],
        invalid: [
            {
                name: 'marks the tags in Twig templates',
                filename: 'test.html.twig',
                code: [
                    '<template>',
                    '    <sw-text-editor v-model:value="item.text" sanitize-input />',
                    '    <sw-text-editor-toolbar :editor="editor" />',
                    '</template>',
                ].join('\n'),
                output: [
                    '<template>',
                    `    ${twigTodo(EDITOR)}`,
                    '    <sw-text-editor v-model:value="item.text" sanitize-input />',
                    `    ${twigTodo(TOOLBAR)}`,
                    '    <sw-text-editor-toolbar :editor="editor" />',
                    '</template>',
                ].join('\n'),
                errors: [{ message: EDITOR }, { message: TOOLBAR }],
            },
            {
                name: 'marks the tags and the script of .vue files',
                filename: 'test.vue',
                code: [
                    '<template>',
                    '    <SwTextEditor v-model:value="text" />',
                    '</template>',
                    '<script>',
                    "Component.extend('acme-editor', 'sw-text-editor', {});",
                    '</script>',
                ].join('\n'),
                output: [
                    '<template>',
                    `    <!-- TODO Codemod(6.8, sw-text-editor): ${EDITOR} -->`,
                    '    <SwTextEditor v-model:value="text" />',
                    '</template>',
                    '<script>',
                    scriptTodo(EDITOR),
                    "Component.extend('acme-editor', 'sw-text-editor', {});",
                    '</script>',
                ].join('\n'),
                errors: [{ message: EDITOR }, { message: EDITOR }],
            },
        ],
    });
});

describe("no-system-config-config", () => {
    const { RuleTester } = require('eslint');
    const rule = require('./upgrade-6-8-todo-rules')['no-system-config-config'];
    const data = require('./upgrade-6-8-todo-data')['no-system-config-config'];

    const member = (name) => data.members.find((entry) => entry.name === name).message;
    const CALL = data.calls[0].message;
    const DECORATOR = data.decorator.message;
    const ROUTE = data.literals[0].message;
    const scriptTodo = (text) => `// TODO Codemod(6.8, system-config-schema): ${text}`;
    const twigTodo = (text) => `{# TODO Codemod(6.8, system-config-schema): ${text} #}`;

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('no-system-config-config (script)', rule, {
        valid: [
            { name: 'ignores getSchema', code: "const tabs = await this.systemConfigApiService.getSchema('AcmePlugin.config');" },
            { name: 'ignores getConfig of other services', code: "const config = await this.configService.getConfig();\nShopware.Service('cmsService').getConfig();" },
            { name: 'ignores config in other components', code: "Component.override('sw-cms-el-config-text', { data() { return { config: {} }; } });" },
            { name: 'ignores a computed config of sw-system-config overrides', code: "Component.override('sw-system-config', { computed: { config() { return {}; } } });" },
            {
                name: 'ignores decorators of other methods',
                code: "Shopware.Application.addServiceProviderDecorator('systemConfigApiService', (service) => {\n    service.batchSave = () => {};\n    return service;\n});",
            },
            { name: 'ignores the get-schema route', code: "const route = '_action/system-config/get-schema';" },
        ],
        invalid: [
            {
                name: 'marks the service call',
                code: "const cards = await this.systemConfigApiService.getConfig('AcmePlugin.config');",
                output: [scriptTodo(CALL), "const cards = await this.systemConfigApiService.getConfig('AcmePlugin.config');"].join('\n'),
                errors: [{ message: CALL }],
            },
            {
                name: 'marks decorators that replace getConfig',
                code: [
                    'const { Application } = Shopware;',
                    "Application.addServiceProviderDecorator('systemConfigApiService', (service) => {",
                    '    const original = service.getConfig.bind(service);',
                    '    service.getConfig = async (domain) => [...(await original(domain)), acmeCard];',
                    '    return service;',
                    '});',
                ].join('\n'),
                output: [
                    'const { Application } = Shopware;',
                    "Application.addServiceProviderDecorator('systemConfigApiService', (service) => {",
                    '    const original = service.getConfig.bind(service);',
                    `    ${scriptTodo(DECORATOR)}`,
                    '    service.getConfig = async (domain) => [...(await original(domain)), acmeCard];',
                    '    return service;',
                    '});',
                ].join('\n'),
                errors: [{ message: DECORATOR }],
            },
            {
                name: 'marks a direct replacement of getConfig',
                code: "Shopware.Service('systemConfigApiService').getConfig = acmeGetConfig;",
                output: [scriptTodo(DECORATOR), "Shopware.Service('systemConfigApiService').getConfig = acmeGetConfig;"].join('\n'),
                errors: [{ message: DECORATOR }],
            },
            {
                name: 'marks the members inside overrides of sw-system-config',
                code: [
                    "Component.override('sw-system-config', {",
                    '    watch: {',
                    '        config() {',
                    '            this.acmeSync();',
                    '        },',
                    '    },',
                    '    methods: {',
                    '        async readConfig() {',
                    '            this.schema = await this.getSchemaForDomain();',
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                output: [
                    "Component.override('sw-system-config', {",
                    '    watch: {',
                    `        ${scriptTodo(member('config'))}`,
                    '        config() {',
                    '            this.acmeSync();',
                    '        },',
                    '    },',
                    '    methods: {',
                    '        async readConfig() {',
                    `            ${scriptTodo(member('getSchemaForDomain'))}`,
                    '            this.schema = await this.getSchemaForDomain();',
                    '        },',
                    '    },',
                    '});',
                ].join('\n'),
                errors: [{ message: member('config') }, { message: member('getSchemaForDomain') }],
            },
            {
                name: 'marks the route',
                code: 'const route = `/api/_action/system-config/schema?domain=${domain}`;',
                output: [scriptTodo(ROUTE), 'const route = `/api/_action/system-config/schema?domain=${domain}`;'].join('\n'),
                errors: [{ message: ROUTE }],
            },
        ],
    });

    new RuleTester({ languageOptions: { parser: require('vue-eslint-parser'), ecmaVersion: 2022 } }).run('no-system-config-config (template)', rule, {
        valid: [
            {
                name: 'ignores slot props named config',
                filename: '/plugin/src/acme-config/acme-config.html.twig',
                code: [
                    '<template>',
                    '    <sw-system-config domain="AcmePlugin.config">',
                    '        <template #card-element="{ element, config }">',
                    '            {{ config[element.name] }}',
                    '        </template>',
                    '    </sw-system-config>',
                    '</template>',
                ].join('\n'),
            },
            {
                name: 'ignores the config key of slot bindings in overrides',
                filename: '/plugin/src/sw-system-config/sw-system-config.html.twig',
                code: [
                    '<template>',
                    '    {% block sw_system_config_content_card %}',
                    '    <slot name="beforeElements" v-bind="{ card, config: actualConfigData[currentSalesChannelId] }"></slot>',
                    '    {% endblock %}',
                    '</template>',
                ].join('\n'),
            },
        ],
        invalid: [
            {
                name: 'marks the config loop variable in overrides of sw_system_config_content_card',
                filename: '/plugin/src/sw-system-config/sw-system-config.html.twig',
                code: [
                    '<template>',
                    '    {% block sw_system_config_content_card %}',
                    '    <mt-card v-for="card in config" :key="card.name" />',
                    '    {% endblock %}',
                    '</template>',
                ].join('\n'),
                output: [
                    '<template>',
                    '    {% block sw_system_config_content_card %}',
                    `    ${twigTodo(member('config'))}`,
                    '    <mt-card v-for="card in config" :key="card.name" />',
                    '    {% endblock %}',
                    '</template>',
                ].join('\n'),
                errors: [{ message: member('config') }],
            },
        ],
    });
});

describe("no-unused-order-components", () => {
    const { RuleTester } = require('eslint');
    const rule = require('./upgrade-6-8-todo-rules')['no-unused-order-components'];
    const data = require('./upgrade-6-8-todo-data')['no-unused-order-components'];

    const CREATE_BASE = data.components['sw-order-create-base'];
    const USER_CARD = data.components['sw-order-user-card'];
    const scriptTodo = (text) => `// TODO Codemod(6.8, order-unused-components): ${text}`;
    const twigTodo = (text) => `{# TODO Codemod(6.8, order-unused-components): ${text} #}`;

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('no-unused-order-components (script)', rule, {
        valid: [
            { name: 'ignores the order create page', code: "Component.override('sw-order-create', {});" },
            { name: 'ignores the successors', code: "Component.override('sw-order-state-history-modal', {});\nComponent.override('sw-order-create-details', {});" },
        ],
        invalid: [
            {
                name: 'marks extensions of a removed component',
                code: "Component.extend('acme-create-base', 'sw-order-create-base', {});",
                output: [scriptTodo(CREATE_BASE), "Component.extend('acme-create-base', 'sw-order-create-base', {});"].join('\n'),
                errors: [{ message: CREATE_BASE }],
            },
        ],
    });

    new RuleTester({ languageOptions: { parser: require('vue-eslint-parser'), ecmaVersion: 2022 } }).run('no-unused-order-components (template)', rule, {
        valid: [
            {
                name: 'ignores the root block of sw-order-create',
                filename: '/plugin/src/sw-order-create/sw-order-create.html.twig',
                code: '<template>\n    {% block sw_order_create %}{% parent %}{% endblock %}\n</template>',
            },
        ],
        invalid: [
            {
                name: 'marks the tags',
                filename: '/plugin/src/acme-order/acme-order.html.twig',
                code: '<template>\n    <sw-order-user-card :current-order="order" />\n</template>',
                output: ['<template>', `    ${twigTodo(USER_CARD)}`, '    <sw-order-user-card :current-order="order" />', '</template>'].join('\n'),
                errors: [{ message: USER_CARD }],
            },
        ],
    });
});

describe("no-vite-8-pitfalls", () => {
    const fs = require('fs');
    const os = require('os');
    const path = require('path');
    const { RuleTester } = require('eslint');
    const rule = require('./upgrade-6-8-todo-rules')['no-vite-8-pitfalls'];
    const data = require('./upgrade-6-8-todo-data')['no-vite-8-pitfalls'];

    const CJS = data.commonJsMessage;
    const CONFIG = data.configMessage;
    const todo = (text) => `// TODO Codemod(6.8, vite-8): ${text}`;

    // An extension with its own node_modules. Packages it does not install are looked up in the Administration.
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'vite-8-pitfalls-'));
    const administration = path.join(root, 'AcmePlugin/src/Resources/app/administration');
    const packages = {
        'cjs-lib': { main: 'index.js' },
        'no-main': {},
        '@acme/cjs': { main: 'dist/index.js', exports: { '.': { require: './dist/index.js', default: './dist/index.js' } } },
        'esm-type': { type: 'module', main: 'index.js' },
        'esm-module-field': { main: 'index.cjs', module: 'index.mjs' },
        'esm-exports': { exports: { '.': { import: './index.mjs', require: './index.cjs' } } },
        'esm-exports-mjs': { exports: './index.mjs' },
    };

    for (const [name, manifest] of Object.entries(packages)) {
        fs.mkdirSync(path.join(administration, 'node_modules', name), { recursive: true });
        fs.writeFileSync(path.join(administration, 'node_modules', name, 'package.json'), JSON.stringify({ name, ...manifest }));
    }

    const source = path.join(administration, 'src/main.js');
    const viteConfig = path.join(administration, 'vite.config.mts');

    describe('no-vite-8-pitfalls', () => {
        afterAll(() => {
            fs.rmSync(root, { recursive: true, force: true });
        });

        new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('rule', rule, {
            valid: [
                { name: 'ignores ESM packages by type', filename: source, code: "import lib from 'esm-type';" },
                { name: 'ignores ESM packages by module field', filename: source, code: "import lib from 'esm-module-field';" },
                { name: 'ignores ESM packages by import condition', filename: source, code: "import lib from 'esm-exports';" },
                { name: 'ignores ESM packages by .mjs exports', filename: source, code: "import lib from 'esm-exports-mjs';" },
                { name: 'ignores ESM packages of the Administration', filename: source, code: "import { defineStore } from 'pinia';\nimport mitt from 'mitt';" },
                { name: 'ignores named and namespace imports of CommonJS packages', filename: source, code: "import { get } from 'cjs-lib';\nimport * as lib from 'cjs-lib';" },
                { name: 'ignores packages that are not installed', filename: source, code: "import lib from 'acme-not-installed';" },
                {
                    name: 'ignores relative, aliased, virtual and asset imports',
                    filename: source,
                    code: [
                        "import template from './acme.html.twig';",
                        "import service from 'src/core/service/acme';",
                        "import useStore from 'shopware:stores/acme';",
                        "import path from 'node:path';",
                        "import fs from 'fs';",
                        "import styles from 'cjs-lib/styles.css';",
                        "import raw from 'cjs-lib?raw';",
                        "import esm from 'cjs-lib/index.mjs';",
                    ].join('\n'),
                },
                { name: 'ignores other files named like a config', filename: path.join(administration, 'src/vite.config.helper.js'), code: 'export default {};' },
            ],
            invalid: [
                {
                    name: 'marks default imports of CommonJS-only packages of the extension',
                    filename: source,
                    code: [
                        "import lib from 'cjs-lib';",
                        "import scoped, { named } from '@acme/cjs';",
                        "import helper from 'cjs-lib/helper';",
                        "import other from 'no-main/other.cjs';",
                    ].join('\n'),
                    output: [
                        todo(CJS),
                        "import lib from 'cjs-lib';",
                        todo(CJS),
                        "import scoped, { named } from '@acme/cjs';",
                        todo(CJS),
                        "import helper from 'cjs-lib/helper';",
                        todo(CJS),
                        "import other from 'no-main/other.cjs';",
                    ].join('\n'),
                    errors: [{ message: CJS }, { message: CJS }, { message: CJS }, { message: CJS }],
                },
                {
                    name: 'falls back to the node_modules of the Administration',
                    filename: path.join(root, 'AcmeApp/Resources/app/administration/src/main.js'),
                    code: "import debounce from 'lodash/debounce';",
                    output: [todo(CJS), "import debounce from 'lodash/debounce';"].join('\n'),
                    errors: [{ message: CJS }],
                },
                {
                    name: 'marks the own Vite config at its top',
                    filename: viteConfig,
                    code: ['/* Vite config of the extension */', "import { defineConfig } from 'vite';", '', 'export default defineConfig({});'].join('\n'),
                    output: [
                        todo(CONFIG),
                        '/* Vite config of the extension */',
                        "import { defineConfig } from 'vite';",
                        '',
                        'export default defineConfig({});',
                    ].join('\n'),
                    errors: [{ message: CONFIG }],
                },
                {
                    name: 'reports a marked Vite config without a fix',
                    filename: viteConfig,
                    code: [todo(CONFIG), 'export default {};'].join('\n'),
                    output: null,
                    errors: [{ message: CONFIG }],
                },
            ],
        });
    });
});

describe("no-vuex-state", () => {
    const { RuleTester } = require('eslint');
    const rule = require('./upgrade-6-8-todo-rules')['no-vuex-state'];
    const data = require('./upgrade-6-8-todo-data')['no-vuex-state'];

    const state = (shape) => data.stateMessage('Shopware.State', shape);
    const todo = (text) => `// TODO Codemod(6.8, vuex-state): ${text}`;
    const VUEX_IMPORT = data.imports[0].message;

    describe('no-vuex-state data', () => {
        it('names the Pinia id of renamed Vuex modules', () => {
            expect(state({ kind: 'get', module: 'swFlowState', rest: '.flow' })).toBe(
                "Shopware.State (Vuex) is removed. Use Shopware.Store.get('swFlow').flow (Pinia id, the Vuex id was swFlowState).",
            );
        });

        it('names the Pinia property of getters that Pinia renamed or dropped', () => {
            expect(state({ kind: 'getter', module: 'swSeoUrl', name: 'getNewOrModifiedUrls' })).toBe(
                "Shopware.State (Vuex) is removed. Pinia getters are store properties: use Shopware.Store.get('swSeoUrl').newOrModifiedUrls (the Vuex getter was getNewOrModifiedUrls).",
            );
            expect(state({ kind: 'getter', module: 'notification', name: 'getGrowlNotificationsObject' })).toBe(
                "Shopware.State (Vuex) is removed. Pinia getters are store properties: use Shopware.Store.get('notification').growlNotifications (the Vuex getter was getGrowlNotificationsObject).",
            );
            expect(state({ kind: 'getter', module: 'swSeoUrl', name: 'isLoading' })).toBe(
                'Shopware.State (Vuex) is removed. The Pinia store swSeoUrl has no isLoading getter; remove this access.',
            );
            expect(state({ kind: 'getter', module: 'cmsPageState', name: 'isSystemDefaultLanguage' })).toBe(
                "Shopware.State (Vuex) is removed. Pinia getters are store properties: use Shopware.Store.get('cmsPage').isSystemDefaultLanguage (Pinia id, the Vuex id was cmsPageState).",
            );
            expect(state({ kind: 'getter' })).toBe(
                'Shopware.State (Vuex) is removed. Pinia getters are store properties: use Shopware.Store.get(id).<getter>.',
            );
        });
    });

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('no-vuex-state (script)', rule, {
        valid: [
            { name: 'ignores Shopware.Store', code: "Shopware.Store.get('swFlow').flow;\nShopware.Store.register({ id: 'acme' });" },
            { name: 'ignores Pinia helpers', code: "const { mapState } = Shopware.Component.getComponentHelper();\nmapState(() => Shopware.Store.get('swFlow'), ['flow']);" },
            { name: 'ignores other State objects', code: "const State = {};\nState.get('x');\nthis.state.get('x');" },
            { name: 'ignores pinia imports', code: "import { defineStore } from 'pinia';" },
        ],
        invalid: [
            {
                name: 'marks Shopware.State by form, with the Pinia id',
                code: [
                    "const flow = Shopware.State.get('swFlowState').flow;",
                    "Shopware.State.getters['cmsPageState/isSystemDefaultLanguage'];",
                    "Shopware.State.commit('swOrder/setCart', cart);",
                    "Shopware.State.dispatch('swOrder/saveOrder', order);",
                    "Shopware.State.registerModule('acmeStore', definition);",
                    "Shopware.State.unregisterModule('acmeStore');",
                ].join('\n'),
                output: [
                    todo(state({ kind: 'get', module: 'swFlowState', rest: '.flow' })),
                    "const flow = Shopware.State.get('swFlowState').flow;",
                    todo(state({ kind: 'getter', module: 'cmsPageState', name: 'isSystemDefaultLanguage' })),
                    "Shopware.State.getters['cmsPageState/isSystemDefaultLanguage'];",
                    todo(state({ kind: 'commit', module: 'swOrder', name: 'setCart' })),
                    "Shopware.State.commit('swOrder/setCart', cart);",
                    todo(state({ kind: 'dispatch', module: 'swOrder', name: 'saveOrder' })),
                    "Shopware.State.dispatch('swOrder/saveOrder', order);",
                    todo(state({ kind: 'registerModule', module: 'acmeStore' })),
                    "Shopware.State.registerModule('acmeStore', definition);",
                    todo(state({ kind: 'unregisterModule', module: 'acmeStore' })),
                    "Shopware.State.unregisterModule('acmeStore');",
                ].join('\n'),
                errors: [
                    { message: state({ kind: 'get', module: 'swFlowState', rest: '.flow' }) },
                    { message: state({ kind: 'getter', module: 'cmsPageState', name: 'isSystemDefaultLanguage' }) },
                    { message: state({ kind: 'commit', module: 'swOrder', name: 'setCart' }) },
                    { message: state({ kind: 'dispatch', module: 'swOrder', name: 'saveOrder' }) },
                    { message: state({ kind: 'registerModule', module: 'acmeStore' }) },
                    { message: state({ kind: 'unregisterModule', module: 'acmeStore' }) },
                ],
            },
            {
                name: 'marks const { State } = Shopware, its uses and the subscriptions',
                code: [
                    'const { State, Mixin } = Shopware;',
                    "State.watch((s) => s.session, callback);",
                    'State.subscribe(callback);',
                    'State.subscribeAction(callback);',
                    'State.list();',
                    'State._store;',
                ].join('\n'),
                output: [
                    todo(state({ kind: 'other' })),
                    'const { State, Mixin } = Shopware;',
                    todo(state({ kind: 'watch' })),
                    "State.watch((s) => s.session, callback);",
                    todo(state({ kind: 'subscribe' })),
                    'State.subscribe(callback);',
                    todo(state({ kind: 'subscribeAction' })),
                    'State.subscribeAction(callback);',
                    todo(state({ kind: 'list' })),
                    'State.list();',
                    todo(state({ kind: 'other' })),
                    'State._store;',
                ].join('\n'),
                errors: [
                    { message: state({ kind: 'other' }) },
                    { message: state({ kind: 'watch' }) },
                    { message: state({ kind: 'subscribe' }) },
                    { message: state({ kind: 'subscribeAction' }) },
                    { message: state({ kind: 'list' }) },
                    { message: state({ kind: 'other' }) },
                ],
            },
            {
                name: 'marks this.$store, the factory container and aliases',
                code: [
                    "this.$store.state.paymentOverviewCardState.cards;",
                    "this.$store.dispatch('swFlowState/fetchTriggerActions');",
                    "const factoryState = Shopware.Application.getContainer('factory').state;",
                    'const store = Shopware.State;',
                ].join('\n'),
                output: [
                    todo(data.stateMessage('this.$store', { kind: 'get', module: 'paymentOverviewCardState', rest: '.cards' })),
                    "this.$store.state.paymentOverviewCardState.cards;",
                    todo(data.stateMessage('this.$store', { kind: 'dispatch', module: 'swFlowState', name: 'fetchTriggerActions' })),
                    "this.$store.dispatch('swFlowState/fetchTriggerActions');",
                    todo(data.stateMessage("Shopware.Application.getContainer('factory').state", { kind: 'other' })),
                    "const factoryState = Shopware.Application.getContainer('factory').state;",
                    todo(state({ kind: 'other' })),
                    'const store = Shopware.State;',
                ].join('\n'),
                errors: [
                    { message: data.stateMessage('this.$store', { kind: 'get', module: 'paymentOverviewCardState', rest: '.cards' }) },
                    { message: data.stateMessage('this.$store', { kind: 'dispatch', module: 'swFlowState', name: 'fetchTriggerActions' }) },
                    { message: data.stateMessage("Shopware.Application.getContainer('factory').state", { kind: 'other' }) },
                    { message: state({ kind: 'other' }) },
                ],
            },
            {
                name: 'marks the mapVuex helpers and vuex imports',
                code: [
                    "import { mapGetters } from 'vuex';",
                    'const { mapVuexState } = Shopware.Component.getComponentHelper();',
                    'export default {',
                    '    computed: {',
                    "        ...mapVuexState('swFlowState', ['flow']),",
                    "        ...Shopware.Component.getComponentHelper().mapVuexGetters('swOrder', ['isLoading']),",
                    '    },',
                    '};',
                ].join('\n'),
                output: [
                    todo(VUEX_IMPORT),
                    "import { mapGetters } from 'vuex';",
                    todo(data.mapHelperMessage('mapVuexState', null)),
                    'const { mapVuexState } = Shopware.Component.getComponentHelper();',
                    'export default {',
                    '    computed: {',
                    `        ${todo(data.mapHelperMessage('mapVuexState', 'swFlowState'))}`,
                    "        ...mapVuexState('swFlowState', ['flow']),",
                    `        ${todo(data.mapHelperMessage('mapVuexGetters', 'swOrder'))}`,
                    "        ...Shopware.Component.getComponentHelper().mapVuexGetters('swOrder', ['isLoading']),",
                    '    },',
                    '};',
                ].join('\n'),
                errors: [
                    { message: VUEX_IMPORT },
                    { message: data.mapHelperMessage('mapVuexState', null) },
                    { message: data.mapHelperMessage('mapVuexState', 'swFlowState') },
                    { message: data.mapHelperMessage('mapVuexGetters', 'swOrder') },
                ],
            },
        ],
    });

    new RuleTester({ languageOptions: { parser: require('@typescript-eslint/parser'), ecmaVersion: 2022, sourceType: 'module' } }).run(
        'no-vuex-state (TypeScript)',
        rule,
        {
            valid: [{ name: 'ignores PiniaRootState', code: 'declare global {\n    interface PiniaRootState {\n        acme: AcmeStore;\n    }\n}' }],
            invalid: [
                {
                    name: 'marks VuexRootState augmentations',
                    code: 'declare global {\n    interface VuexRootState {\n        acme: AcmeState;\n    }\n}',
                    output: `declare global {\n    ${todo(data.rootStateMessage)}\n    interface VuexRootState {\n        acme: AcmeState;\n    }\n}`,
                    errors: [{ message: data.rootStateMessage }],
                },
            ],
        },
    );

    new RuleTester({ languageOptions: { parser: require('vue-eslint-parser'), ecmaVersion: 2022 } }).run('no-vuex-state (template)', rule, {
        valid: [
            {
                name: 'ignores other identifiers and a store property',
                filename: 'acme-card.html.twig',
                code: '<template>\n    <div>{{ store.$store }} {{ flow }}</div>\n</template>',
            },
        ],
        invalid: [
            {
                name: 'marks $store in Twig templates, in directives and in Twig output',
                filename: 'acme-card.html.twig',
                code: [
                    '<template>',
                    '    <div',
                    '        :class="{ busy: $store.state.swFlowState.isLoading }"',
                    '    >',
                    "        {{ $store.getters['swOrder/currency'] }}",
                    '        {{ $store.state.cmsPageState.currentPage.name }}',
                    '    </div>',
                    '</template>',
                ].join('\n'),
                output: [
                    '<template>',
                    `    {# TODO Codemod(6.8, vuex-state): ${data.stateMessage('$store', { kind: 'get', module: 'swFlowState', rest: '.isLoading' })} #}`,
                    '    <div',
                    '        :class="{ busy: $store.state.swFlowState.isLoading }"',
                    '    >',
                    `        {# TODO Codemod(6.8, vuex-state): ${data.stateMessage('$store', { kind: 'getter', module: 'swOrder', name: 'currency' })} #}`,
                    "        {{ $store.getters['swOrder/currency'] }}",
                    `        {# TODO Codemod(6.8, vuex-state): ${data.stateMessage('$store', { kind: 'get', module: 'cmsPageState', rest: '.currentPage' })} #}`,
                    '        {{ $store.state.cmsPageState.currentPage.name }}',
                    '    </div>',
                    '</template>',
                ].join('\n'),
                errors: [
                    { message: data.stateMessage('$store', { kind: 'get', module: 'swFlowState', rest: '.isLoading' }) },
                    { message: data.stateMessage('$store', { kind: 'getter', module: 'swOrder', name: 'currency' }) },
                    { message: data.stateMessage('$store', { kind: 'get', module: 'cmsPageState', rest: '.currentPage' }) },
                ],
            },
            {
                name: 'marks $store in .vue templates and this.$store in their script',
                filename: 'acme-card.vue',
                code: [
                    '<template>',
                    '    <span>{{ $store }}</span>',
                    '</template>',
                    '<script>',
                    "export default { created() { this.$store.commit('acme/set', 1); } };",
                    '</script>',
                ].join('\n'),
                output: [
                    '<template>',
                    `    <!-- TODO Codemod(6.8, vuex-state): ${data.stateMessage('$store', { kind: 'other' })} -->`,
                    '    <span>{{ $store }}</span>',
                    '</template>',
                    '<script>',
                    todo(data.stateMessage('this.$store', { kind: 'commit', module: 'acme', name: 'set' })),
                    "export default { created() { this.$store.commit('acme/set', 1); } };",
                    '</script>',
                ].join('\n'),
                errors: [
                    { message: data.stateMessage('$store', { kind: 'other' }) },
                    { message: data.stateMessage('this.$store', { kind: 'commit', module: 'acme', name: 'set' }) },
                ],
            },
        ],
    });
});

describe("no-worker-notification", () => {
    const { RuleTester } = require('eslint');
    const rule = require('./upgrade-6-8-todo-rules')['no-worker-notification'];
    const data = require('./upgrade-6-8-todo-data')['no-worker-notification'];

    const GLOBAL = data.globals[0].message;
    const LISTENER = data.imports[0].message;
    const FACTORY = data.imports[1].message;
    const ROUTE = data.literals[0].message;
    const todo = (text) => `// TODO Codemod(6.8, worker-notification): ${text}`;

    new RuleTester({ languageOptions: { ecmaVersion: 2022, sourceType: 'module' } }).run('no-worker-notification', rule, {
        valid: [
            { name: 'ignores the message stats service', code: "Shopware.Service('messageStatsService').getStats();\nconst url = '/_info/message-stats.json';" },
            { name: 'ignores the notification store', code: "Shopware.Store.get('notification').workerProcessPollInterval;" },
            { name: 'ignores other container factories', code: "Shopware.Application.getContainer('factory').component;\nthis.workerNotification;" },
            { name: 'ignores other worker imports', code: "import AdminWorker from 'src/core/worker/admin-worker';" },
        ],
        invalid: [
            {
                name: 'marks Shopware.WorkerNotification, also destructured',
                code: [
                    "Shopware.WorkerNotification.register('AcmeIndexingMessage', {",
                    "    name: 'Acme\\\\Indexing\\\\Message',",
                    '    fn: (next) => next(),',
                    '});',
                    'const { WorkerNotification } = Shopware;',
                    "WorkerNotification.remove('DalIndexingMessage');",
                ].join('\n'),
                output: [
                    todo(GLOBAL),
                    "Shopware.WorkerNotification.register('AcmeIndexingMessage', {",
                    "    name: 'Acme\\\\Indexing\\\\Message',",
                    '    fn: (next) => next(),',
                    '});',
                    'const { WorkerNotification } = Shopware;',
                    todo(GLOBAL),
                    "WorkerNotification.remove('DalIndexingMessage');",
                ].join('\n'),
                errors: [{ message: GLOBAL }, { message: GLOBAL }],
            },
            {
                name: 'marks the container factory, the config flag and the route',
                code: [
                    "const factory = Shopware.Application.getContainer('factory').workerNotification;",
                    'if (Shopware.Context.app.config.adminWorker?.enableQueueStatsWorker) {}',
                    'const { enableQueueStatsWorker } = adminWorker;',
                    "this.httpClient.get('/_info/queue.json');",
                ].join('\n'),
                output: [
                    todo(data.containerMessage),
                    "const factory = Shopware.Application.getContainer('factory').workerNotification;",
                    todo(data.configMessage),
                    'if (Shopware.Context.app.config.adminWorker?.enableQueueStatsWorker) {}',
                    todo(data.configMessage),
                    'const { enableQueueStatsWorker } = adminWorker;',
                    todo(ROUTE),
                    "this.httpClient.get('/_info/queue.json');",
                ].join('\n'),
                errors: [{ message: data.containerMessage }, { message: data.configMessage }, { message: data.configMessage }, { message: ROUTE }],
            },
            {
                name: 'marks imports of the listener and the factory',
                code: [
                    "import WorkerNotificationListener, { POLL_BACKGROUND_INTERVAL } from 'src/core/worker/worker-notification-listener';",
                    "import type { NotificationWorkerOptions } from 'src/core/factory/worker-notification.factory';",
                ].join('\n'),
                output: [
                    todo(LISTENER),
                    "import WorkerNotificationListener, { POLL_BACKGROUND_INTERVAL } from 'src/core/worker/worker-notification-listener';",
                    todo(FACTORY),
                    "import type { NotificationWorkerOptions } from 'src/core/factory/worker-notification.factory';",
                ].join('\n'),
                errors: [{ message: LISTENER }, { message: FACTORY }],
                languageOptions: { parser: require('@typescript-eslint/parser') },
            },
        ],
    });
});
