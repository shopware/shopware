/**
 * @sw-package framework
 *
 * The codemods `admin:upgrade-extensions` can run, keyed by the Shopware major
 * whose upgrade they prepare. A run for a target applies every codemod of that
 * major and of all earlier ones, so an extension can skip a major.
 */

export type CodemodScope = 'script' | 'template' | 'both';

/** `fix` rewrites code and may mark what it cannot rewrite; the other action only marks spots with comments. */
type CodemodAction = 'fix' | 'todo';

interface BaseCodemod {
    /** Stable id used in `--with` and in reports. */
    id: string;
    title: string;
    /** The Shopware major that needs this change, e.g. "6.8". */
    target: string;
    /**
     * The first Shopware version that runs the code this codemod writes, e.g. "6.7.3.0", and "6.0.0.0" when every
     * Shopware 6 version runs it. When a codemod can write several replacements, the newest of them decides. For a
     * codemod that only writes comments, it is the first version that has the replacement they name. A run with an older
     * `--min-version` leaves the codemod out.
     */
    since: string;
    /** Opt-in codemods only run when named via `--with`. */
    optIn: boolean;
    /** Defaults to `fix`. */
    action?: CodemodAction;
    /** Heading `--list` groups the codemods of a major under. */
    group?: string;
    /** Extensions the codemod leaves alone, by name: the ones that provide what it marks. */
    skipExtensions?: string[];
}

interface CodemodRule {
    rule: string;
    options?: Record<string, unknown>;
}

export interface EslintCodemod extends BaseCodemod, CodemodRule {
    kind: 'eslint';
    /** A second rule that finishes what `rule` starts. Only both together give code that runs, so they share one `since`. */
    followUp?: CodemodRule;
    scope: CodemodScope;
}

export interface SfcMigrationCodemod extends BaseCodemod {
    kind: 'sfc-migration';
}

export type Codemod = EslintCodemod | SfcMigrationCodemod;

/** Renames the tag of a component, e.g. `sw-switch-field` to `mt-switch`. */
const COMPONENT_NAME_RULE = 'sw-deprecation-rules/no-deprecated-components';
/** Rewrites the props, events and slots that changed with the tag. */
const COMPONENT_USAGE_RULE = 'sw-deprecation-rules/no-deprecated-component-usage';

/**
 * The components `code-mods.js` migrated: the ones whose `mt-*` replacement is a drop-in for extensions. A component
 * whose replacement took `v-model` later than the others has its own codemod, so `--min-version` can leave it out alone.
 */
const MT_COMPONENTS = [
    'sw-button',
    'sw-alert',
    'sw-colorpicker',
    'sw-text-field',
    'sw-card',
    'sw-email-field',
    'sw-textarea-field',
    'sw-datepicker',
    'sw-icon',
    'sw-url-field',
    'sw-select-field',
    'sw-password-field',
];

/** What `MT_COMPONENTS` become, and the `mt-*` components an extension may use already. */
const MT_COMPONENT_USAGES = [
    'mt-button',
    'mt-banner',
    'mt-colorpicker',
    'mt-text-field',
    'mt-card',
    'mt-email-field',
    'mt-textarea',
    'mt-datepicker',
    'mt-icon',
    'mt-url-field',
    'mt-select',
    'mt-password-field',
    'mt-tabs',
    'mt-progress-bar',
    'mt-floating-ui',
];

export const CODEMODS: Codemod[] = [
    {
        id: 'compat-conditions',
        title: 'Vue compat conditions',
        target: '6.6',
        since: '6.7.0.0',
        optIn: false,
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-compat-conditions',
        scope: 'script',
    },
    {
        id: 'empty-listeners',
        title: 'Empty listeners() methods',
        target: '6.6',
        since: '6.0.0.0',
        optIn: false,
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-empty-listeners',
        scope: 'script',
    },
    {
        id: 'explicit-emits',
        title: 'Explicit emits',
        target: '6.6',
        since: '6.0.0.0',
        optIn: false,
        kind: 'eslint',
        rule: 'sw-core-rules/require-explicit-emits',
        scope: 'script',
    },
    {
        id: 'mt-components',
        title: 'sw-* components → mt-*',
        target: '6.7',
        since: '6.6.2.0',
        optIn: false,
        kind: 'eslint',
        rule: COMPONENT_NAME_RULE,
        options: { fix: true, activatedComponents: MT_COMPONENTS },
        followUp: { rule: COMPONENT_USAGE_RULE, options: { activatedComponents: MT_COMPONENT_USAGES } },
        scope: 'template',
    },
    {
        id: 'mt-number-field',
        title: 'sw-number-field → mt-number-field',
        target: '6.7',
        since: '6.6.5.0',
        optIn: false,
        kind: 'eslint',
        rule: COMPONENT_NAME_RULE,
        options: { fix: true, activatedComponents: ['sw-number-field'] },
        followUp: { rule: COMPONENT_USAGE_RULE, options: { activatedComponents: ['mt-number-field'] } },
        scope: 'template',
    },
    {
        id: 'mt-switch',
        title: 'sw-switch-field → mt-switch',
        target: '6.7',
        since: '6.7.0.0',
        optIn: false,
        kind: 'eslint',
        rule: COMPONENT_NAME_RULE,
        options: { fix: true, activatedComponents: ['sw-switch-field'] },
        followUp: { rule: COMPONENT_USAGE_RULE, options: { activatedComponents: ['mt-switch'] } },
        scope: 'template',
    },
    {
        id: 'mt-checkbox',
        title: 'sw-checkbox-field → mt-checkbox',
        target: '6.7',
        since: '6.7.5.0',
        optIn: false,
        kind: 'eslint',
        rule: COMPONENT_NAME_RULE,
        options: { fix: true, activatedComponents: ['sw-checkbox-field'] },
        followUp: { rule: COMPONENT_USAGE_RULE, options: { activatedComponents: ['mt-checkbox'] } },
        scope: 'template',
    },
    {
        id: 'entity-listing-data-source',
        title: 'sw-entity-listing data-source',
        target: '6.7',
        since: '6.7.8.0',
        optIn: false,
        kind: 'eslint',
        rule: COMPONENT_USAGE_RULE,
        options: { activatedComponents: ['sw-entity-listing'] },
        scope: 'template',
    },
    {
        id: 'mt-empty-state',
        title: 'sw-empty-state → mt-empty-state',
        target: '6.7',
        since: '6.7.1.0',
        optIn: false,
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-sw-empty-state-usage',
        scope: 'template',
    },
    {
        id: 'mt-components-6.8',
        title: 'sw-skeleton-bar & co. → mt-*',
        target: '6.8',
        since: '6.6.2.0',
        optIn: false,
        group: 'Components',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-deprecated-components-6-8',
        options: { fix: true, activatedComponents: ['sw-skeleton-bar', 'sw-progress-bar'] },
        scope: 'template',
    },
    {
        id: 'mt-loader',
        title: 'sw-loader → mt-loader',
        target: '6.8',
        since: '6.7.12.0',
        optIn: false,
        group: 'Components',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-sw-loader-usage',
        scope: 'template',
    },
    {
        id: 'mt-tabs',
        title: 'sw-tabs → mt-tabs',
        target: '6.8',
        since: '6.7.14.0',
        optIn: false,
        group: 'Components',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/migrate-sw-tabs',
        scope: 'template',
    },
    {
        id: 'sw-text-editor',
        title: 'sw-text-editor → mt-text-editor',
        target: '6.8',
        since: '6.7.0.0',
        optIn: false,
        action: 'todo',
        group: 'Components',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-sw-text-editor',
        scope: 'both',
    },
    {
        id: 'removed-form-components',
        title: 'Removed form components',
        target: '6.8',
        since: '6.6.3.0',
        optIn: false,
        group: 'Components',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-removed-form-components',
        scope: 'both',
    },
    {
        id: 'order-state-select-props',
        title: 'sw-order-state-select-v2 props',
        target: '6.8',
        since: '6.7.16.0',
        optIn: false,
        group: 'Components',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-order-state-select-v2-styles',
        scope: 'template',
    },
    {
        id: 'sw-popover',
        title: 'sw-popover resize-width',
        target: '6.8',
        since: '6.7.7.0',
        optIn: false,
        group: 'Components',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-sw-popover-resize-width',
        scope: 'template',
    },
    {
        id: 'twig-block-renames',
        title: 'Renamed Twig blocks',
        target: '6.8',
        since: '6.7.17.0',
        optIn: false,
        group: 'Twig blocks',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-renamed-twig-blocks',
        scope: 'template',
    },
    {
        id: 'twig-block-removals',
        title: 'Removed Twig blocks',
        target: '6.8',
        since: '6.8.0.0',
        optIn: false,
        action: 'todo',
        group: 'Twig blocks',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-removed-twig-blocks',
        scope: 'template',
    },
    {
        id: 'filter-computeds',
        title: 'dateFilter/assetFilter computeds',
        target: '6.8',
        since: '6.0.0.0',
        optIn: false,
        group: 'Component members',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-removed-filter-computeds',
        scope: 'both',
    },
    {
        id: 'order-list-helpers',
        title: 'Order list delivery helpers',
        target: '6.8',
        since: '6.7.1.0',
        optIn: false,
        group: 'Component members',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-order-list-delivery-helpers',
        scope: 'both',
    },
    {
        id: 'order-detail-store',
        title: 'Order detail loading/editing',
        target: '6.8',
        since: '6.7.0.0',
        optIn: false,
        action: 'todo',
        group: 'Component members',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-order-detail-loading-members',
        scope: 'both',
    },
    {
        id: 'order-promotion-toggle',
        title: 'Automatic promotion toggle',
        target: '6.8',
        since: '6.7.0.0',
        optIn: false,
        action: 'todo',
        group: 'Component members',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-order-promotion-toggle',
        scope: 'both',
    },
    {
        id: 'order-unused-components',
        title: 'Unused order components',
        target: '6.8',
        since: '6.0.0.0',
        optIn: false,
        action: 'todo',
        group: 'Component members',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-unused-order-components',
        scope: 'both',
    },
    {
        id: 'order-shipping-costs',
        title: 'Shipping cost editing',
        target: '6.8',
        since: '6.6.4.0',
        optIn: false,
        action: 'todo',
        group: 'Component members',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-order-detail-shipping-costs',
        scope: 'both',
    },
    {
        id: 'product-states',
        title: 'Product states → productType',
        target: '6.8',
        since: '6.7.9.0',
        optIn: false,
        action: 'todo',
        group: 'Component members',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-product-states',
        scope: 'both',
    },
    {
        id: 'system-config-schema',
        title: 'sw-system-config config/getConfig',
        target: '6.8',
        since: '6.7.16.0',
        optIn: false,
        action: 'todo',
        group: 'Component members',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-system-config-config',
        scope: 'both',
    },
    {
        id: 'product-advanced-mode',
        title: 'Product detail advanced mode',
        target: '6.8',
        since: '6.0.0.0',
        optIn: false,
        action: 'todo',
        group: 'Component members',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-product-advanced-mode',
        scope: 'both',
    },
    {
        id: 'custom-field-set-loaders',
        title: 'Custom-field set loaders',
        target: '6.8',
        since: '6.4.1.0',
        optIn: false,
        action: 'todo',
        group: 'Component members',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-custom-field-set-loaders',
        scope: 'script',
    },
    {
        id: 'rule-condition-components',
        title: 'Legacy rule condition components',
        target: '6.8',
        since: '6.7.18.0',
        optIn: false,
        action: 'todo',
        group: 'Component members',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-legacy-rule-conditions',
        scope: 'both',
    },
    {
        id: 'agentic-commerce-ui',
        title: 'Agentic Commerce Admin UI',
        target: '6.8',
        since: '6.0.0.0',
        optIn: false,
        action: 'todo',
        group: 'Component members',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-agentic-commerce-ui',
        scope: 'both',
        // It brings the UI itself when the core does not.
        skipExtensions: ['SwagAgenticCommerce'],
    },
    {
        id: 'media-grid-deselect',
        title: 'sw-media-grid outside click',
        target: '6.8',
        since: '6.7.16.0',
        optIn: false,
        action: 'todo',
        group: 'Component members',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-media-grid-outside-click',
        scope: 'both',
    },
    {
        id: 'settings-product-promotion-members',
        title: 'Settings/product/promotion members',
        target: '6.8',
        since: '6.7.10.0',
        optIn: false,
        action: 'todo',
        group: 'Component members',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-removed-module-members',
        scope: 'both',
    },
    {
        id: 'flag-gated-behaviour',
        title: 'Flag-gated behaviour',
        target: '6.8',
        since: '6.8.0.0',
        optIn: false,
        action: 'todo',
        group: 'Component members',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-flag-gated-behaviour',
        scope: 'script',
    },
    {
        id: 'service-calls',
        title: 'Removed service methods',
        target: '6.8',
        since: '6.7.13.1',
        optIn: false,
        action: 'todo',
        group: 'Global APIs',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-removed-service-methods',
        scope: 'script',
    },
    {
        id: 'composition-api-private',
        title: 'Private Composition API calls',
        target: '6.8',
        since: '6.7.14.0',
        optIn: false,
        action: 'todo',
        group: 'Global APIs',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-private-composition-api',
        scope: 'script',
    },
    {
        id: 'vuex-state',
        title: 'Vuex Shopware.State → Pinia',
        target: '6.8',
        since: '6.7.0.0',
        optIn: false,
        action: 'todo',
        group: 'Global APIs',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-vuex-state',
        scope: 'both',
    },
    {
        id: 'axios-v1',
        title: 'axios v1 CancelToken',
        target: '6.8',
        since: '6.7.17.0',
        optIn: false,
        action: 'todo',
        group: 'Global APIs',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-axios-cancel-token',
        scope: 'script',
    },
    {
        id: 'vite-8',
        title: 'Vite 8 config and CJS imports',
        target: '6.8',
        since: '6.8.0.0',
        optIn: false,
        action: 'todo',
        group: 'Global APIs',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-vite-8-pitfalls',
        scope: 'script',
    },
    {
        id: 'worker-notification',
        title: 'Shopware.WorkerNotification',
        target: '6.8',
        since: '6.7.1.0',
        optIn: false,
        action: 'todo',
        group: 'Global APIs',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-worker-notification',
        scope: 'script',
    },
    {
        id: 'mail-template-api',
        title: 'Mail template APIs',
        target: '6.8',
        since: '6.8.0.0',
        optIn: false,
        action: 'todo',
        group: 'Global APIs',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-removed-mail-template-api',
        scope: 'both',
    },
    {
        id: 'cms-helpers',
        title: 'CMS page override helpers',
        target: '6.8',
        since: '6.7.2.0',
        optIn: false,
        action: 'todo',
        group: 'Global APIs',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-removed-cms-helpers',
        scope: 'script',
    },
    {
        id: 'module-snippets',
        title: 'Module snippets property',
        target: '6.8',
        since: '6.7.3.0',
        optIn: false,
        group: 'Global APIs',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-module-snippets-property',
        scope: 'script',
    },
    {
        id: 'vite-8-glob',
        title: 'Vite 8 glob patterns',
        target: '6.8',
        since: '6.7.0.0',
        optIn: false,
        group: 'Global APIs',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-import-meta-glob-extglob',
        scope: 'script',
    },
    {
        id: 'tc-translation',
        title: '$tc → $t',
        target: '6.8',
        since: '6.7.0.0',
        optIn: false,
        group: 'Global APIs',
        kind: 'eslint',
        rule: 'sw-core-rules/no-tc-translation',
        scope: 'both',
    },
    {
        id: 'asset-paths',
        title: '.png/.jpg images → .webp',
        target: '6.8',
        since: '6.7.6.0',
        optIn: false,
        group: 'Assets and snippets',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-removed-image-assets',
        scope: 'both',
    },
    {
        id: 'snippet-keys',
        title: 'Removed snippet keys',
        target: '6.8',
        since: '6.7.17.0',
        optIn: false,
        group: 'Assets and snippets',
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-removed-snippet-keys',
        scope: 'both',
    },
    {
        id: 'sfc-migration',
        title: 'Options API → SFC',
        target: '6.8',
        since: '6.7.17.0',
        optIn: true,
        kind: 'sfc-migration',
    },
    {
        id: 'mt-radio-group',
        title: 'sw-radio-field → mt-radio-group-root',
        target: '6.9',
        since: '6.7.18.0',
        optIn: false,
        kind: 'eslint',
        rule: 'sw-deprecation-rules/no-sw-radio-field-usage',
        scope: 'template',
    },
];

function compareVersions(left: string, right: string): number {
    const leftParts = left.split('.').map(Number);
    const rightParts = right.split('.').map(Number);

    for (let index = 0; index < Math.max(leftParts.length, rightParts.length); index++) {
        const difference = (leftParts[index] ?? 0) - (rightParts[index] ?? 0);

        if (difference !== 0) {
            return difference;
        }
    }

    return 0;
}

export function availableTargets(codemods: Codemod[] = CODEMODS): string[] {
    return [...new Set(codemods.map((codemod) => codemod.target))].sort(compareVersions);
}

export class CodemodSelectionError extends Error {}

/** Throws a {@link CodemodSelectionError} unless the value is a Shopware version such as "6.6.10.0" or "6.7". */
export function assertMinVersion(minVersion: string): void {
    if (!/^\d+(\.\d+){1,3}$/.test(minVersion)) {
        throw new CodemodSelectionError(`--min-version must be a Shopware version like "6.6.10.0", got "${minVersion}".`);
    }
}

/**
 * The rules of a codemod under the names the runner configures and finds them by. Several codemods run the component
 * rules, each for its own components, so those get a name per codemod. Every other rule keeps its own name, and with it
 * the `eslint-disable` comments an extension has for it.
 */
export function codemodRules(codemod: EslintCodemod): Array<CodemodRule & { name: string }> {
    return [{ rule: codemod.rule, options: codemod.options }, ...(codemod.followUp ? [codemod.followUp] : [])].map(
        ({ rule, options }) => ({
            rule,
            options,
            name: [COMPONENT_NAME_RULE, COMPONENT_USAGE_RULE].includes(rule) ? `${rule}/${codemod.id}` : rule,
        }),
    );
}

/** Whether the code of the codemod needs a newer Shopware than the given one. Missing version parts count as 0. */
export function needsNewerVersion(codemod: Codemod, version: string): boolean {
    return compareVersions(codemod.since, version) > 0;
}

/**
 * Every codemod up to the target, opt-in ones included so a dry run can point them out.
 * Throws a {@link CodemodSelectionError} for a target or opt-in id this Administration does not ship.
 */
export function selectCodemods(target: string, optIns: string[], codemods: Codemod[] = CODEMODS): Codemod[] {
    const targets = availableTargets(codemods);
    const newest = targets[targets.length - 1];

    if (!/^\d+\.\d+$/.test(target)) {
        throw new CodemodSelectionError(`--target must be a Shopware major like "${newest}", got "${target}".`);
    }

    if (compareVersions(target, newest) > 0) {
        throw new CodemodSelectionError(
            `This Administration ships codemods up to ${newest}. ` +
                `Update Shopware to get the codemods for ${target}, then run this again.`,
        );
    }

    if (!targets.includes(target)) {
        throw new CodemodSelectionError(`There are no codemods for ${target}. Available targets: ${targets.join(', ')}.`);
    }

    const optInIds = codemods.filter((codemod) => codemod.optIn).map((codemod) => codemod.id);
    const unknownOptIns = optIns.filter((id) => !optInIds.includes(id));

    if (unknownOptIns.length > 0) {
        throw new CodemodSelectionError(
            `--with names unknown codemod(s): ${unknownOptIns.join(', ')}. Opt-in codemods: ${optInIds.join(', ')}.`,
        );
    }

    const tooNew = codemods.filter((codemod) => optIns.includes(codemod.id) && compareVersions(codemod.target, target) > 0);

    if (tooNew.length > 0) {
        throw new CodemodSelectionError(
            tooNew.map((codemod) => `--with=${codemod.id} needs --target=${codemod.target} or newer.`).join(' '),
        );
    }

    return codemods.filter((codemod) => compareVersions(codemod.target, target) <= 0);
}
