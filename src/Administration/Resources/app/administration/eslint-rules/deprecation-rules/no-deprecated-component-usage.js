/**
 * @sw-package framework
 *
 * Checks if converted components still use the old logic, props, etc. and fixes it where possible.
 * Each component has its own check in `no-deprecated-component-usage-checks/`.
 * Pass the option 'disableFix' to only report.
 *
 * @type {import('eslint').Rule.RuleModule}
 */

const { handleMtBanner } = require('./no-deprecated-component-usage-checks/mt-banner.check');
const { handleMtButton } = require('./no-deprecated-component-usage-checks/mt-button.check');
const { handleMtCard } = require('./no-deprecated-component-usage-checks/mt-card.check');
const { handleMtCheckbox } = require('./no-deprecated-component-usage-checks/mt-checkbox.check');
const { handleMtColorpicker } = require('./no-deprecated-component-usage-checks/mt-colorpicker.check');
const { handleMtDatepicker } = require('./no-deprecated-component-usage-checks/mt-datepicker.check');
const { handleMtFloatingUi } = require('./no-deprecated-component-usage-checks/mt-floating-ui.check');
const { handleMtIcon } = require('./no-deprecated-component-usage-checks/mt-icon.check');
const { handleMtNumberField } = require('./no-deprecated-component-usage-checks/mt-number-field.check');
const { handleMtPasswordField } = require('./no-deprecated-component-usage-checks/mt-password-field.check');
const { handleMtProgressBar } = require('./no-deprecated-component-usage-checks/mt-progress-bar.check');
const { handleMtSelect } = require('./no-deprecated-component-usage-checks/mt-select.check');
const { handleMtSwitch } = require('./no-deprecated-component-usage-checks/mt-switch.check');
const { handleMtTabs } = require('./no-deprecated-component-usage-checks/mt-tabs.check');
const { handleMtTextField } = require('./no-deprecated-component-usage-checks/mt-text-field.check');
const { handleMtTextarea } = require('./no-deprecated-component-usage-checks/mt-textarea.check');
const { handleMtUrlField } = require('./no-deprecated-component-usage-checks/mt-url-field.check');
const { handleSwEntityListing } = require('./no-deprecated-component-usage-checks/sw-entity-listing.check');

const CHECKS_BY_COMPONENT = new Map([
    ['mt-button', handleMtButton],
    ['mt-icon', handleMtIcon],
    ['mt-card', handleMtCard],
    ['mt-text-field', handleMtTextField],
    ['mt-switch', handleMtSwitch],
    ['mt-number-field', handleMtNumberField],
    ['mt-checkbox', handleMtCheckbox],
    ['mt-tabs', handleMtTabs],
    ['mt-select', handleMtSelect],
    ['mt-textarea', handleMtTextarea],
    ['mt-banner', handleMtBanner],
    ['mt-datepicker', handleMtDatepicker],
    ['mt-colorpicker', handleMtColorpicker],
    ['mt-email-field', handleMtTextField],
    ['mt-password-field', handleMtPasswordField],
    ['mt-url-field', handleMtUrlField],
    ['mt-progress-bar', handleMtProgressBar],
    ['mt-floating-ui', handleMtFloatingUi],
    ['sw-entity-listing', handleSwEntityListing],
]);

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
                enum: [
                    'disableFix',
                    'enableFix',
                ],
            },
        ],
    },
    /** @param {RuleContext} context */
    create(context) {
        return context.sourceCode.parserServices.defineTemplateBodyVisitor({
            VElement(node) {
                CHECKS_BY_COMPONENT.get(node.name)?.(context, node);
            },
        });
    },
};
