/**
 * @sw-package framework
 */

const { RuleTester } = require('eslint');
const rule = require('./no-deprecated-component-usage');

const tester = new RuleTester({
    languageOptions: {
        parser: require('vue-eslint-parser'),
        ecmaVersion: 2015,
    },
});

const tpl = (inner) => `<template>${inner}</template>`;

const valid = (name, inner) => ({ name, filename: 'test.html.twig', code: tpl(inner) });

function invalid(name, code, output, errors, { disableFix = true } = {}) {
    const errorObjects = (Array.isArray(errors) ? errors : [errors]).map((e) =>
        typeof e === 'string' ? { message: e } : e,
    );
    const cases = [
        {
            name,
            filename: 'test.html.twig',
            code: tpl(code),
            ...(output !== null ? { output: tpl(output) } : {}),
            errors: errorObjects,
        },
    ];
    if (disableFix && output !== null) {
        cases.push({
            name: `${name} [disableFix]`,
            filename: 'test.html.twig',
            options: ['disableFix'],
            code: tpl(code),
            errors: errorObjects,
        });
    }
    return cases;
}

function valueModelCases(comp, { vModelMsg, updateEventMsg = 'The "update:value" event is deprecated. Use "update:mode-value" instead.' } = {}) {
    return [
        ...invalid(`${comp}: value prop`, `<${comp} value="v" />`, `<${comp} model-value="v" />`, `[${comp}] The "value" prop is deprecated. Use "model-value" instead.`),
        ...invalid(`${comp}: :value prop`, `<${comp} :value="v" />`, `<${comp} :model-value="v" />`, `[${comp}] The "value" prop is deprecated. Use "model-value" instead.`),
        ...invalid(
            `${comp}: v-model:value`,
            `<${comp} v-model:value="v" />`,
            `<${comp} v-model="v" />`,
            `[${comp}] ${vModelMsg ?? 'The "value" prop is deprecated. Use "model-value" instead.'}`,
        ),
        ...invalid(`${comp}: @update:value`, `<${comp} @update:value="fn" />`, `<${comp} @update:model-value="fn" />`, `[${comp}] ${updateEventMsg}`),
    ];
}

function labelSlotCases(comp, msg = 'The "label" slot is deprecated. Use the "label" prop instead.') {
    return [
        ...invalid(
            `${comp}: #label slot`,
            `<${comp}><template #label>My Label</template></${comp}>`,
            `<${comp}><!-- Slot "label" was removed and should be replaced with "label" prop. Previous value was: My Label --></${comp}>`,
            `[${comp}] ${msg}`,
        ),
        ...invalid(
            `${comp}: v-slot:label`,
            `<${comp}><template v-slot:label>My Label</template></${comp}>`,
            `<${comp}><!-- Slot "label" was removed and should be replaced with "label" prop. Previous value was: My Label --></${comp}>`,
            `[${comp}] ${msg}`,
        ),
    ];
}

function removedPropCases(comp, prop, msg) {
    return [
        ...invalid(`${comp}: ${prop}`, `<${comp} ${prop} />`, `<${comp}  />`, `[${comp}] ${msg}`),
        ...invalid(`${comp}: :${prop}`, `<${comp} :${prop}="true" />`, `<${comp}  />`, `[${comp}] ${msg}`),
    ];
}

tester.run('no-deprecated-component-usage', rule, {
    valid: [
        { name: 'Empty file', filename: 'test.html.twig', code: '' },
        valid('mt-banner valid', '<mt-banner variant="attention" bannerIndex="1" hide-icon />'),
        valid('mt-button valid', '<mt-button variant="primary" />'),
        valid('mt-button bound variant', '<mt-button :variant="v" />'),
        valid('mt-card valid', '<mt-card />'),
        valid('mt-checkbox valid', '<mt-checkbox v-model="checked" :partial="true" @update:modelValue="fn" />'),
        valid('mt-colorpicker valid', '<mt-colorpicker v-model="color" />'),
        valid('mt-datepicker valid', '<mt-datepicker v-model="date" />'),
        valid('mt-email-field valid', '<mt-email-field v-model="email" size="default" />'),
        valid('mt-floating-ui valid (camel)', '<mt-floating-ui isOpened />'),
        valid('mt-floating-ui valid (kebab)', '<mt-floating-ui :is-opened="open" />'),
        valid('mt-icon valid', '<mt-icon name="regular-times" size="16px" />'),
        valid('mt-number-field valid', '<mt-number-field v-model="n" />'),
        valid('mt-password-field valid', '<mt-password-field v-model="pw" size="default" />'),
        valid('mt-progress-bar valid', '<mt-progress-bar :model-value="50" :max-value="100" />'),
        valid('mt-select valid', '<mt-select v-model="v" :options="opts" />'),
        valid('mt-switch valid', '<mt-switch v-model="v" removeTopMargin />'),
        valid('mt-tabs valid', '<mt-tabs :items="items" vertical />'),
        valid('mt-text-field valid', '<mt-text-field v-model="v" size="default" />'),
        valid('mt-textarea valid', '<mt-textarea v-model="v" />'),
        valid('mt-url-field valid', '<mt-url-field v-model="url" />'),
        valid('sw-entity-listing valid', '<sw-entity-listing :data-source="items" />'),
    ],
    invalid: [
        // mt-banner
        ...invalid('mt-banner: notificationIndex', '<mt-banner notificationIndex="1" />', '<mt-banner bannerIndex="1" />', '[mt-banner] The "notificationIndex" prop is deprecated. Use "bannerIndex" instead.'),
        ...invalid('mt-banner: appearance', '<mt-banner appearance="default" />', '<mt-banner  />', '[mt-banner] The "appearance" prop is deprecated. Remove it.'),
        ...invalid('mt-banner: showIcon bare', '<mt-banner showIcon />', '<mt-banner  />', '[mt-banner] The "showIcon" prop is deprecated. Use "hideIcon" instead.'),
        ...invalid('mt-banner: showIcon valued', '<mt-banner showIcon="true" />', '<mt-banner hide-icon="!(true)" />', '[mt-banner] The "showIcon" prop is deprecated. Use "hideIcon" instead.'),
        ...invalid('mt-banner: variant warning', '<mt-banner variant="warning" />', '<mt-banner variant="attention" />', '[mt-banner] The value "warning" for prop "variant" is deprecated. Use "attention" instead.'),
        ...invalid('mt-banner: variant error', '<mt-banner variant="error" />', '<mt-banner variant="critical" />', '[mt-banner] The value "error" for prop "variant" is deprecated. Use "critical" instead.'),
        ...invalid('mt-banner: variant success', '<mt-banner variant="success" />', '<mt-banner variant="positive" />', '[mt-banner] The value "success" for prop "variant" is deprecated. Use "positive" instead.'),
        ...invalid('mt-banner: #actions slot', '<mt-banner><template #actions><button /></template></mt-banner>', '<mt-banner><!-- Slot "actions" was removed and has no replacement. --></mt-banner>', '[mt-banner] The "actions" slot is deprecated. Remove it.'),

        // mt-button
        ...invalid('mt-button: missing variant', '<mt-button>Click</mt-button>', '<mt-button variant="secondary">Click</mt-button>', '[mt-button] No variant defined. Please use the "secondary" prop instead.'),
        ...invalid('mt-button: variant ghost', '<mt-button variant="ghost">Click</mt-button>', '<mt-button variant="primary" ghost>Click</mt-button>', '[mt-button] The "variant" prop with value "ghost" is deprecated. Please use the "primary" prop in combination with "ghost" prop instead.'),
        ...invalid('mt-button: variant danger', '<mt-button variant="danger">Click</mt-button>', '<mt-button variant="critical">Click</mt-button>', '[mt-button] The "variant" prop with value "danger" is deprecated. Please use the "critical" prop instead.'),
        ...invalid('mt-button: variant ghost-danger', '<mt-button variant="ghost-danger">Click</mt-button>', '<mt-button variant="critical" ghost>Click</mt-button>', '[mt-button] The "variant" prop with value "ghost-danger" is deprecated. Please use the "critical" prop in combination with "ghost" prop instead.'),
        ...invalid('mt-button: variant contrast', '<mt-button variant="contrast">Click</mt-button>', '<mt-button variant="TODO-Codemod-Variant-Contrast-Was-Removed">Click</mt-button>', '[mt-button] The "variant" prop with value "contrast" is deprecated without replacement.'),
        ...invalid('mt-button: variant context', '<mt-button variant="context">Click</mt-button>', '<mt-button variant="TODO-Codemod-Variant-Context-Was-Removed">Click</mt-button>', '[mt-button] The "variant" prop with value "context" is deprecated without replacement.'),
        ...invalid('mt-button: router-link static', '<mt-button variant="primary" router-link="/home">Click</mt-button>', `<mt-button variant="primary" @click="$router.push('/home')">Click</mt-button>`, '[mt-button] The "router-link" prop is deprecated without replacement.'),
        ...invalid('mt-button: :router-link bound', '<mt-button variant="primary" :router-link="{ name: \'home\' }">Click</mt-button>', `<mt-button variant="primary" @click="$router.push({ name: 'home' })">Click</mt-button>`, '[mt-button] The "router-link" prop is deprecated without replacement.'),

        // mt-card
        ...invalid('mt-card: ai-badge', '<mt-card ai-badge></mt-card>', '<mt-card >\n              <slot name="title"><sw-ai-copilot-badge /></slot>\n              </mt-card>', '[mt-card] The "ai-badge" prop is deprecated. Please use the AI badge directly in the slot.'),
        ...invalid('mt-card: :ai-badge', '<mt-card :ai-badge="hasAi"></mt-card>', '<mt-card >\n              <slot name="title"><sw-ai-copilot-badge v-if="hasAi" /></slot>\n              </mt-card>', '[mt-card] The "ai-badge" prop is deprecated. Please use the AI badge directly in the slot.'),
        ...removedPropCases('mt-card', 'content-padding', 'The "content-padding" prop was removed.'),

        // mt-checkbox
        ...invalid('mt-checkbox: value (no fix)', '<mt-checkbox value="v" />', null, '[mt-checkbox] The "value" prop is deprecated. Use "v-model" instead.', { disableFix: false }),
        ...invalid('mt-checkbox: :value (no fix)', '<mt-checkbox :value="v" />', null, '[mt-checkbox] The "value" prop is deprecated. Use "v-model" instead.', { disableFix: false }),
        ...invalid('mt-checkbox: #hint slot', '<mt-checkbox><template #hint>My Hint</template></mt-checkbox>', '<mt-checkbox><!-- Slot "hint" was removed and should be replaced with "label" prop. Previous value was: My Hint --></mt-checkbox>', '[mt-checkbox] The "hint" slot is deprecated. Use the "label" prop instead.'),
        ...removedPropCases('mt-checkbox', 'id', 'The "id" prop is deprecated. Remove it without replacement.'),
        ...removedPropCases('mt-checkbox', 'ghostValue', 'The "ghostValue" prop is deprecated. Remove it without replacement.'),
        ...removedPropCases('mt-checkbox', 'padded', 'The "padded" prop is deprecated. Remove it without replacement.'),
        ...invalid('mt-checkbox: partlyChecked', '<mt-checkbox partlyChecked />', '<mt-checkbox partial />', '[mt-checkbox] The "partlyChecked" prop is deprecated. Use "partial" instead.'),
        ...invalid('mt-checkbox: :partly-checked', '<mt-checkbox :partly-checked="true" />', '<mt-checkbox :partial="true" />', '[mt-checkbox] The "partlyChecked" prop is deprecated. Use "partial" instead.'),
        ...invalid('mt-checkbox: @update:value', '<mt-checkbox @update:value="fn" />', '<mt-checkbox @update:modelValue="fn" />', '[mt-checkbox] The "update:value" event is deprecated. Use "update:modelValue" instead.'),

        // mt-colorpicker
        ...valueModelCases('mt-colorpicker'),
        ...labelSlotCases('mt-colorpicker'),

        // mt-datepicker
        ...valueModelCases('mt-datepicker', { vModelMsg: 'The "v-model:value" binding is deprecated. Use "v-model" instead.' }),
        ...labelSlotCases('mt-datepicker'),

        // mt-email-field & mt-text-field
        ...['mt-text-field', 'mt-email-field'].flatMap((comp) => [
            ...valueModelCases(comp),
            ...invalid(`${comp}: size="medium"`, `<${comp} size="medium" />`, `<${comp} size="default" />`, `[${comp}] The "size" prop value "medium" is deprecated. Use "default" instead.`),
            ...removedPropCases(comp, 'isInvalid', 'The "isInvalid" prop is deprecated. Remove it.'),
            ...removedPropCases(comp, 'aiBadge', 'The "aiBadge" prop is deprecated. Remove it.'),
            ...invalid(`${comp}: @base-field-mounted`, `<${comp} @base-field-mounted="fn" />`, `<${comp}  />`, `[${comp}] The "base-field-mounted" event is deprecated. Remove it.`),
            ...labelSlotCases(comp),
        ]),

        // mt-floating-ui
        ...invalid('mt-floating-ui: missing isOpened', '<mt-floating-ui />', '<mt-floating-ui :isOpened="true" />', '[mt-floating-ui] The floating-ui is not opened by default. Please set the "isOpened" prop to "true" to maintain backward compatibility.'),

        // mt-icon
        ...invalid('mt-icon: small', '<mt-icon small />', '<mt-icon size="16px" />', '[mt-icon] The "small" prop is deprecated. Please use the "size" prop with value "16px" instead.'),
        ...invalid('mt-icon: small with size', '<mt-icon small size="20px" />', '<mt-icon  size="20px" />', '[mt-icon] The "small" prop is deprecated. Please use the "size" prop with value "16px" instead.'),
        ...invalid('mt-icon: :large', '<mt-icon :large="true" />', '<mt-icon size="32px" />', '[mt-icon] The "large" prop is deprecated. Please use the "size" prop with value "32px" instead.'),
        ...invalid('mt-icon: large with :size', '<mt-icon large :size="s" />', '<mt-icon  :size="s" />', '[mt-icon] The "large" prop is deprecated. Please use the "size" prop with value "32px" instead.'),

        // mt-number-field
        ...valueModelCases('mt-number-field'),
        ...labelSlotCases('mt-number-field'),

        // mt-password-field
        ...valueModelCases('mt-password-field'),
        ...invalid('mt-password-field: size="medium"', '<mt-password-field size="medium" />', '<mt-password-field size="default" />', '[mt-password-field] The "size" prop value "medium" is deprecated. Use "default" instead.'),
        ...removedPropCases('mt-password-field', 'isInvalid', 'The "isInvalid" prop is deprecated. Remove it.'),
        ...invalid('mt-password-field: @base-field-mounted', '<mt-password-field @base-field-mounted="fn" />', '<mt-password-field  />', '[mt-password-field] The "base-field-mounted" event is deprecated. Remove it.'),
        ...labelSlotCases('mt-password-field'),
        ...invalid('mt-password-field: #hint slot', '<mt-password-field><template #hint>My Hint</template></mt-password-field>', '<mt-password-field><!-- Slot "hint" was removed and should be replaced with "hint" prop. Previous value was: My Hint --></mt-password-field>', '[mt-password-field] The "hint" slot is deprecated. Use the "hint" prop instead.'),

        // mt-progress-bar
        ...invalid('mt-progress-bar: missing max-value', '<mt-progress-bar />', '<mt-progress-bar :max-value="100" />', '[mt-progress-bar] The "max-value" prop has no default anymore. Set it to 100 to keep the previous behavior.'),
        ...invalid('mt-progress-bar: value prop', '<mt-progress-bar value="5" :max-value="100" />', '<mt-progress-bar model-value="5" :max-value="100" />', '[mt-progress-bar] The "value" prop is deprecated. Use "model-value" instead.'),
        ...invalid('mt-progress-bar: :value prop', '<mt-progress-bar :value="5" :max-value="100" />', '<mt-progress-bar :model-value="5" :max-value="100" />', '[mt-progress-bar] The "value" prop is deprecated. Use "model-value" instead.'),
        ...invalid('mt-progress-bar: v-model:value', '<mt-progress-bar v-model:value="v" :max-value="100" />', '<mt-progress-bar v-model="v" :max-value="100" />', '[mt-progress-bar] The "value" prop is deprecated. Use "model-value" instead.'),
        ...invalid('mt-progress-bar: @update:value', '<mt-progress-bar @update:value="fn" :max-value="100" />', '<mt-progress-bar @update:model-value="fn" :max-value="100" />', '[mt-progress-bar] The "update:value" event is deprecated. Use "update:mode-value" instead.'),

        // mt-select
        ...valueModelCases('mt-select', { vModelMsg: 'The "v-model:value" binding is deprecated. Use "v-model" instead.' }),
        ...invalid('mt-select: v-on:update:value', '<mt-select v-on:update:value="fn" />', '<mt-select v-on:update:model-value="fn" />', '[mt-select] The "update:value" event is deprecated. Use "update:mode-value" instead.'),
        ...removedPropCases('mt-select', 'aside', 'The "aside" prop was removed without a replacement.'),
        ...invalid('mt-select: children without slot', '<mt-select><option>A</option></mt-select>', '<mt-select><!-- TODO Codemod: Remove the "default" slot and use the "options" prop instead -->\n<option>A</option></mt-select>', '[mt-select] The "default" slot is deprecated. Use the "options" prop instead.'),
        ...invalid('mt-select: #default slot', '<mt-select><template #default><option>A</option></template></mt-select>', '<mt-select><!-- TODO Codemod: Remove the "default" slot and use the "options" prop instead -->\n<template #default><option>A</option></template></mt-select>', '[mt-select] The "default" slot is deprecated. Use the "options" prop instead.'),
        ...invalid('mt-select: #label slot', '<mt-select><template #label>Lbl</template></mt-select>', '<mt-select><!-- TODO Codemod: Remove the "label" slot and use the "label" prop instead -->\n<template #label>Lbl</template></mt-select>', '[mt-select] The "label" slot is deprecated. Use the "label" prop instead.'),

        // mt-switch
        ...invalid('mt-switch: noMarginTop', '<mt-switch noMarginTop />', '<mt-switch removeTopMargin />', '[mt-switch] The "noMarginTop" prop is removed. Use "removeTopMargin" instead.'),
        ...invalid('mt-switch: :no-margin-top', '<mt-switch :no-margin-top="true" />', '<mt-switch :removeTopMargin="true" />', '[mt-switch] The "noMarginTop" prop is removed. Use "removeTopMargin" instead.'),
        ...removedPropCases('mt-switch', 'size', 'The "size" prop is removed with no replacement.'),
        ...removedPropCases('mt-switch', 'id', 'The "id" prop is removed with no replacement.'),
        ...invalid('mt-switch: value', '<mt-switch value="v" />', '<mt-switch model-value="v" />', '[mt-switch] The "value" prop is removed. Use "model-value" instead.'),
        ...invalid('mt-switch: :value', '<mt-switch :value="v" />', '<mt-switch :model-value="v" />', '[mt-switch] The "value" prop is removed. Use "model-value" instead.'),
        ...invalid('mt-switch: v-model:value', '<mt-switch v-model:value="v" />', '<mt-switch v-model="v" />', '[mt-switch] The "value" prop is removed. Use "v-model" instead.'),
        ...removedPropCases('mt-switch', 'ghostValue', 'The "ghostValue" prop is removed.'),
        ...removedPropCases('mt-switch', 'padded', 'The "padded" prop is removed.'),
        ...removedPropCases('mt-switch', 'partlyChecked', 'The "partlyChecked" prop is removed.'),
        ...labelSlotCases('mt-switch', 'The "label" slot is removed. Use the "label" prop instead.'),
        ...invalid('mt-switch: #hint slot', '<mt-switch><template #hint>My Hint</template></mt-switch>', '<mt-switch><!-- Slot "hint" was removed with no replacement. --></mt-switch>', '[mt-switch] The "hint" slot is removed with no replacement.'),

        // mt-tabs
        ...invalid('mt-tabs: isVertical', '<mt-tabs :items="[]" isVertical />', '<mt-tabs :items="[]" vertical />', '[mt-tabs] The property "isVertical" was renamed to "vertical".'),
        ...invalid('mt-tabs: :is-vertical', '<mt-tabs :items="[]" :is-vertical="true" />', '<mt-tabs :items="[]" :vertical="true" />', '[mt-tabs] The property "isVertical" was renamed to "vertical".'),
        ...removedPropCases('mt-tabs', 'alignRight', 'The property "alignRight" was removed.').map((c) => ({
            ...c,
            code: c.code.replace('<mt-tabs', '<mt-tabs :items="[]"'),
            ...(c.output ? { output: c.output.replace('<mt-tabs', '<mt-tabs :items="[]"') } : {}),
        })),
        ...invalid(
            'mt-tabs: #default slot with sw-tabs-item',
            '<mt-tabs><template #default><sw-tabs-item name="tab1">Tab 1</sw-tabs-item></template></mt-tabs>',
            `<mt-tabs :items="[\n    {\n        'label': 'Tab 1',\n        'name': 'tab1'\n    }\n]"><!-- TODO Codemod: This slot is not used anymore. Please use the "items" property instead. -->\n<template #default><sw-tabs-item name="tab1">Tab 1</sw-tabs-item></template></mt-tabs>`,
            '[mt-tabs] The default slot usage in mt-tabs was removed and replaced with the property "items".',
        ),
        ...invalid(
            'mt-tabs: direct sw-tabs-item children with $t()',
            '<mt-tabs><sw-tabs-item :route="routeObj">{{ $t(\'my.tab\') }}</sw-tabs-item></mt-tabs>',
            `<mt-tabs :items="[\n    {\n        'label': $t('my.tab'),\n        'name': 'routeObj'\n    }\n]"><!-- TODO Codemod: This slot is not used anymore. Please use the "items" property instead. --><sw-tabs-item :route="routeObj">{{ $t('my.tab') }}</sw-tabs-item></mt-tabs>`,
            '[mt-tabs] The default slot usage in mt-tabs was removed and replaced with the property "items".',
        ),

        // mt-textarea
        ...valueModelCases('mt-textarea', { vModelMsg: 'The "v-model:value" binding is deprecated. Use "v-model" instead.' }),
        ...labelSlotCases('mt-textarea'),

        // mt-url-field
        ...valueModelCases('mt-url-field'),
        ...labelSlotCases('mt-url-field'),
        ...invalid('mt-url-field: #hint slot', '<mt-url-field><template #hint>My Hint</template></mt-url-field>', '<mt-url-field><!-- Slot "hint" was removed without replacement. Previous value was: My Hint --></mt-url-field>', '[mt-url-field] The "hint" slot is deprecated.'),

        // sw-entity-listing
        ...invalid('sw-entity-listing: :items', '<sw-entity-listing :items="products" />', '<sw-entity-listing :data-source="products" />', '[sw-entity-listing] The "items" prop is deprecated and will be removed in v6.8.0. Please use "data-source" instead.'),
        ...invalid('sw-entity-listing: items', '<sw-entity-listing items="products" />', '<sw-entity-listing data-source="products" />', '[sw-entity-listing] The "items" prop is deprecated and will be removed in v6.8.0. Please use "data-source" instead.'),
    ],
});
