const fs = require('fs');
const path = require('path');

const { handleMtButton } = require('./no-deprecated-component-usage-checks/mt-button.check');
const { handleMtIcon } = require('./no-deprecated-component-usage-checks/mt-icon.check')
const { handleMtCard } = require("./no-deprecated-component-usage-checks/mt-card.check");
const { handleMtTextField } = require("./no-deprecated-component-usage-checks/mt-text-field.check");
const { handleMtSwitch } = require("./no-deprecated-component-usage-checks/mt-switch.check");
const { handleMtNumberField } = require("./no-deprecated-component-usage-checks/mt-number-field.check");
const { handleMtCheckbox } = require("./no-deprecated-component-usage-checks/mt-checkbox.check");
const { handleMtTabs } = require("./no-deprecated-component-usage-checks/mt-tabs.check");
const { handleMtSelect } = require("./no-deprecated-component-usage-checks/mt-select.check");
const { handleMtTextarea } = require("./no-deprecated-component-usage-checks/mt-textarea.check");
const { handleMtBanner } = require("./no-deprecated-component-usage-checks/mt-banner.check");
const { handleMtDatepicker } = require("./no-deprecated-component-usage-checks/mt-datepicker.check");
const { handleMtColorpicker } = require("./no-deprecated-component-usage-checks/mt-colorpicker.check");
const { handleMtEmailField } = require("./no-deprecated-component-usage-checks/mt-email-field.check");
const { handleMtPasswordField } = require("./no-deprecated-component-usage-checks/mt-password-field.check");
const { handleMtUrlField } = require("./no-deprecated-component-usage-checks/mt-url-field.check");
const { handleMtProgressBar } = require("./no-deprecated-component-usage-checks/mt-progress-bar.check");
const { handleMtFloatingUi } = require("./no-deprecated-component-usage-checks/mt-floating-ui.check");
const { handleSwEntityListing } = require("./no-deprecated-component-usage-checks/sw-entity-listing.check");

/* eslint-disable max-len */

const CHECKS = {
    'mt-button': handleMtButton,
    'mt-icon': handleMtIcon,
    'mt-card': handleMtCard,
    'mt-text-field': handleMtTextField,
    'mt-switch': handleMtSwitch,
    'mt-number-field': handleMtNumberField,
    'mt-checkbox': handleMtCheckbox,
    'mt-tabs': handleMtTabs,
    'mt-select': handleMtSelect,
    'mt-textarea': handleMtTextarea,
    'mt-banner': handleMtBanner,
    'mt-datepicker': handleMtDatepicker,
    'mt-colorpicker': handleMtColorpicker,
    'mt-email-field': handleMtEmailField,
    'mt-password-field': handleMtPasswordField,
    'mt-url-field': handleMtUrlField,
    'mt-progress-bar': handleMtProgressBar,
    'mt-floating-ui': handleMtFloatingUi,
    'sw-entity-listing': handleSwEntityListing,
};

/**
 * @sw-package framework
 *
 * This rule checks if converted components still use the old logic, props, etc.
 * It checks every component unless the option "activatedComponents" names some.
 *
 * @type {import('eslint').Rule.RuleModule}
 */
module.exports = {
    meta: {
        type: 'problem',
        fixable: 'code',
        docs: {
            description: 'No usage of deprecated components',
            recommended: true,
        },
        schema: [
            {
                anyOf: [
                    {
                        enum: ['disableFix', 'enableFix'],
                    },
                    {
                        type: 'object',
                        properties: {
                            activatedComponents: {
                                type: 'array',
                                items: {
                                    enum: Object.keys(CHECKS),
                                },
                            },
                        },
                        additionalProperties: false,
                    },
                ],
            }
        ]
    },
    /** @param {RuleContext} context */
    create(context) {
        const activatedComponents = context.options[0]?.activatedComponents ?? Object.keys(CHECKS);

        return context.sourceCode.parserServices.defineTemplateBodyVisitor(
            // Event handlers for <template> tags
            {
                VElement(node) {
                    if (activatedComponents.includes(node.name)) {
                        CHECKS[node.name](context, node);
                    }
                },
            }
        )
    }
};
