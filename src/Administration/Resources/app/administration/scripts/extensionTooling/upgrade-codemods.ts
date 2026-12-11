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
    /** Opt-in codemods only run when named via `--with`. */
    optIn: boolean;
    /** Defaults to `fix`. */
    action?: CodemodAction;
    /** Heading `--list` groups the codemods of a major under. */
    group?: string;
    /** Extensions the codemod leaves alone, by name: the ones that provide what it marks. */
    skipExtensions?: string[];
}

export interface EslintCodemod extends BaseCodemod {
    kind: 'eslint';
    rule: string;
    options?: Record<string, unknown>;
    scope: CodemodScope;
}

export interface SfcMigrationCodemod extends BaseCodemod {
    kind: 'sfc-migration';
}

export type Codemod = EslintCodemod | SfcMigrationCodemod;

/** One row of the tables below: what differs between the ESLint codemods of a section. */
type EslintRow = Pick<EslintCodemod, 'id' | 'title' | 'rule' | 'scope' | 'action' | 'options' | 'skipExtensions'>;

/**
 * A codemod that rewrites code. `rule` is a rule name of `sw-deprecation-rules`,
 * or a full `plugin/rule` name for a rule of another plugin.
 */
function fix(id: string, title: string, rule: string, scope: CodemodScope, more: Partial<EslintRow> = {}): EslintRow {
    return { id, title, rule: rule.includes('/') ? rule : `sw-deprecation-rules/${rule}`, scope, ...more };
}

/** A codemod that only marks the spots it finds with a comment; takes the arguments of {@link fix}. */
function todo(id: string, title: string, rule: string, scope: CodemodScope, more: Partial<EslintRow> = {}): EslintRow {
    return { ...fix(id, title, rule, scope, more), action: 'todo' };
}

/** The ESLint codemods `--list` shows under one heading of a major, or ungrouped without a heading. */
function section(target: string, group: string | undefined, rows: EslintRow[]): EslintCodemod[] {
    return rows.map((row) => ({ ...row, target, group, optIn: false, kind: 'eslint' }));
}

/** The components `code-mods.js` migrated: the ones whose `mt-*` replacement is a drop-in for extensions. */
const MT_COMPONENTS = [
    'sw-button',
    'sw-alert',
    'sw-colorpicker',
    'sw-text-field',
    'sw-card',
    'sw-email-field',
    'sw-switch-field',
    'sw-textarea-field',
    'sw-datepicker',
    'sw-icon',
    'sw-url-field',
    'sw-select-field',
    'sw-checkbox-field',
    'sw-number-field',
    'sw-password-field',
];

// The order of the rows is the order of the report and of `--list`.
const CODEMODS_6_6 = section('6.6', undefined, [
    fix('compat-conditions', 'Vue compat conditions', 'no-compat-conditions', 'script'),
    fix('empty-listeners', 'Empty listeners() methods', 'no-empty-listeners', 'script'),
    fix('explicit-emits', 'Explicit emits', 'sw-core-rules/require-explicit-emits', 'script'),
]);

const CODEMODS_6_7 = section('6.7', undefined, [
    fix('mt-components', 'sw-* components → mt-*', 'no-deprecated-components', 'template', {
        options: { fix: true, activatedComponents: MT_COMPONENTS },
    }),
    fix('mt-component-usage', 'Deprecated mt-* props and events', 'no-deprecated-component-usage', 'template'),
    fix('mt-empty-state', 'sw-empty-state → mt-empty-state', 'no-sw-empty-state-usage', 'template'),
]);

const COMPONENTS_6_8 = section('6.8', 'Components', [
    fix('mt-components-6.8', 'sw-loader & co. → mt-*', 'no-deprecated-components-6-8', 'template', {
        options: { fix: true, activatedComponents: ['sw-loader', 'sw-skeleton-bar', 'sw-progress-bar'] },
    }),
    fix('mt-tabs', 'sw-tabs → mt-tabs', 'migrate-sw-tabs', 'template'),
    todo('sw-text-editor', 'sw-text-editor → mt-text-editor', 'no-sw-text-editor', 'both'),
    fix('removed-form-components', 'Removed form components', 'no-removed-form-components', 'both'),
    fix('order-state-select-props', 'sw-order-state-select-v2 props', 'no-order-state-select-v2-styles', 'template'),
    fix('sw-popover', 'sw-popover resize-width', 'no-sw-popover-resize-width', 'template'),
]);

const TWIG_BLOCKS_6_8 = section('6.8', 'Twig blocks', [
    fix('twig-block-renames', 'Renamed Twig blocks', 'no-renamed-twig-blocks', 'template'),
    todo('twig-block-removals', 'Removed Twig blocks', 'no-removed-twig-blocks', 'template'),
]);

const COMPONENT_MEMBERS_6_8 = section('6.8', 'Component members', [
    fix('filter-computeds', 'dateFilter/assetFilter computeds', 'no-removed-filter-computeds', 'both'),
    fix('order-list-helpers', 'Order list delivery helpers', 'no-order-list-delivery-helpers', 'both'),
    todo('order-detail-store', 'Order detail loading/editing', 'no-order-detail-loading-members', 'both'),
    todo('order-promotion-toggle', 'Automatic promotion toggle', 'no-order-promotion-toggle', 'both'),
    todo('order-unused-components', 'Unused order components', 'no-unused-order-components', 'both'),
    todo('order-shipping-costs', 'Shipping cost editing', 'no-order-detail-shipping-costs', 'both'),
    todo('product-states', 'Product states → productType', 'no-product-states', 'both'),
    todo('system-config-schema', 'sw-system-config config/getConfig', 'no-system-config-config', 'both'),
    todo('product-advanced-mode', 'Product detail advanced mode', 'no-product-advanced-mode', 'both'),
    todo('custom-field-set-loaders', 'Custom-field set loaders', 'no-custom-field-set-loaders', 'script'),
    todo('rule-condition-components', 'Legacy rule condition components', 'no-legacy-rule-conditions', 'both'),
    todo('agentic-commerce-ui', 'Agentic Commerce Admin UI', 'no-agentic-commerce-ui', 'both', {
        // It brings the UI itself when the core does not.
        skipExtensions: ['SwagAgenticCommerce'],
    }),
    todo('media-grid-deselect', 'sw-media-grid outside click', 'no-media-grid-outside-click', 'both'),
    todo('settings-product-promotion-members', 'Settings/product/promotion members', 'no-removed-module-members', 'both'),
    todo('flag-gated-behaviour', 'Flag-gated behaviour', 'no-flag-gated-behaviour', 'script'),
]);

const GLOBAL_APIS_6_8 = section('6.8', 'Global APIs', [
    todo('service-calls', 'Removed service methods', 'no-removed-service-methods', 'script'),
    todo('composition-api-private', 'Private Composition API calls', 'no-private-composition-api', 'script'),
    todo('vuex-state', 'Vuex Shopware.State → Pinia', 'no-vuex-state', 'both'),
    todo('axios-v1', 'axios v1 CancelToken', 'no-axios-cancel-token', 'script'),
    todo('vite-8', 'Vite 8 config and CJS imports', 'no-vite-8-pitfalls', 'script'),
    todo('worker-notification', 'Shopware.WorkerNotification', 'no-worker-notification', 'script'),
    todo('mail-template-api', 'Mail template APIs', 'no-removed-mail-template-api', 'both'),
    todo('cms-helpers', 'CMS page override helpers', 'no-removed-cms-helpers', 'script'),
    fix('module-snippets', 'Module snippets property', 'no-module-snippets-property', 'script'),
    fix('vite-8-glob', 'Vite 8 glob patterns', 'no-import-meta-glob-extglob', 'script'),
    fix('tc-translation', '$tc → $t', 'sw-core-rules/no-tc-translation', 'both'),
]);

const ASSETS_AND_SNIPPETS_6_8 = section('6.8', 'Assets and snippets', [
    fix('asset-paths', '.png/.jpg images → .webp', 'no-removed-image-assets', 'both'),
    fix('snippet-keys', 'Removed snippet keys', 'no-removed-snippet-keys', 'both'),
]);

export const CODEMODS: Codemod[] = [
    ...CODEMODS_6_6,
    ...CODEMODS_6_7,
    ...COMPONENTS_6_8,
    ...TWIG_BLOCKS_6_8,
    ...COMPONENT_MEMBERS_6_8,
    ...GLOBAL_APIS_6_8,
    ...ASSETS_AND_SNIPPETS_6_8,
    { id: 'sfc-migration', title: 'Options API → SFC', target: '6.8', optIn: true, kind: 'sfc-migration' },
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
