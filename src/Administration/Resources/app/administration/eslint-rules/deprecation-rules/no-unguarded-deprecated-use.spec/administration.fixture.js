/**
 * @sw-package framework
 */

const fs = require('fs');
const os = require('os');
const path = require('path');

/**
 * A text block of a snapshot report, as `composer admin:generate-public-api` writes one per unit.
 */
function report(lines) {
    return `# Unit\n\n\`\`\`text\n${lines.join('\n')}\n\`\`\`\n`;
}

/** The snapshot and the sources of a small Administration, by path below its root. */
const FILES = {
    'public-api/index.json': '{}',
    'public-api/app/sw-host.api.md': report([
        'component sw-host  public  js',
        '  source src/app/sw-host/index.js',
        '  template src/app/sw-host/sw-host.html.twig',
        '',
        'inject',
        '  orderApi from orderService',
        '',
        'computed',
        '  deprecatedOldTotal: any  [deprecated tag:v6.8.0] [private]',
        '  oldTotal: any  [deprecated tag:v6.8.0]',
        '  total: any',
        '',
        'methods',
        '  onLaterSave(): any  [deprecated tag:v6.9.0]',
        '  onOldSave(): any  [deprecated tag:v6.8.0]',
        '  onSave(): any',
        '  onSearch(term: any): any  [deprecated tag:v6.8.0]',
    ]),
    'public-api/app/sw-child.api.md': report([
        'component sw-child  public  js',
        '  source src/app/sw-child/index.js',
        '  template src/app/sw-child/sw-child.html.twig',
        '  extends sw-host',
        '',
        'methods',
        '  onOldSave(): any',
    ]),
    'public-api/app/sw-old-card.api.md': report([
        'component sw-old-card  public  js  [deprecated tag:v6.8.0]',
        '  source src/app/sw-old-card/index.js',
    ]),
    'public-api/app/sw-field.api.md': report([
        'component sw-field  public  js',
        '  source src/app/sw-field/index.js',
        '',
        'props',
        '  label?: string  default=null',
        '  legacy?: boolean  default=false  [deprecated tag:v6.8.0]',
    ]),
    'public-api/app/sw-switch.api.md': report([
        'component sw-switch  public  ts',
        '  source src/app/sw-switch/index.ts',
        '',
        'props',
        '  useNew?: boolean  default=false',
    ]),
    'public-api/app/sw-tip.api.md': report([
        'component sw-tip  public  ts',
        '  source src/app/sw-tip/index.ts',
    ]),
    'public-api/app/sw-retired.api.md': report([
        'component sw-retired  public  js  [deprecated tag:v6.8.0]',
        '  source src/app/sw-retired/index.js',
        '  template src/app/sw-retired/sw-retired.html.twig',
    ]),
    'public-api/core/order-service.api.md': report([
        'service orderService  public',
        '  source src/core/order.service.js',
        '',
        'methods',
        '  toggle(): any  [deprecated tag:v6.8.0]',
    ]),
    'public-api/core/shopware.api.md': report([
        'global Shopware  public',
        '  source src/core/shopware.js',
        '',
        'properties',
        '  State: any  [deprecated tag:v6.8.0]',
        '  Store: any',
    ]),
    'src/app/sw-host/index.js': `
export default {
    computed: {
        oldTotal() {
            Shopware.Feature.triggerDeprecationOrThrow('V6_8_0_0', 'sw-host.oldTotal is deprecated.');
            return 1;
        },
    },
    methods: {
        onOldSave() {
            Shopware.Feature.triggerDeprecationOrThrow('V6_8_0_0', 'sw-host.onOldSave() is deprecated.');
        },
        onLaterSave() {
            Shopware.Feature.triggerDeprecationOrThrow('V6_9_0_0', 'sw-host.onLaterSave() is deprecated.');
        },
        // eslint-disable-next-line sw-deprecation-rules/require-deprecation-guard -- the old select calls it on every search
        onSearch() {},
    },
};
`,
    'src/app/sw-old-card/index.js': "export default { template: '<div />', deprecated: '6.8' };",
    'src/app/sw-field/index.js': `
export default {
    props: {
        legacy: { type: Boolean, deprecated: { version: 'v6.8.0.0', comment: 'Use label instead.' } },
    },
};
`,
    'src/app/sw-switch/index.ts': `
export default {
    computed: {
        isNew(): boolean {
            if (this.useNew) {
                return true;
            }
            Shopware.Feature.triggerDeprecationOrThrow('V6_9_0_0', 'The old usage of "sw-switch" is deprecated.', {
                _blame: 'author',
            });
            return false;
        },
    },
};
`,
    'src/app/sw-tip/index.ts': `
export default {
    computed: {
        useMeteorComponent(): boolean {
            if (Shopware.Feature.isActive('V6_8_0_0')) {
                return true;
            }
            Shopware.Feature.triggerDeprecationOrThrow('V6_8_0_0', 'The old usage of "sw-tip" is deprecated.', {
                _blame: 'author',
            });
            return false;
        },
    },
};
`,
    'src/core/order.service.js': `
export default class OrderService {
    toggle() {
        Shopware.Feature.triggerDeprecationOrThrow('V6_8_0_0', 'orderService.toggle() is deprecated.');
    }
}
`,
    'src/core/shopware.js': `
export default class ShopwareClass {
    get State() {
        this.Feature.triggerDeprecationOrThrow('V6_8_0_0', 'Shopware.State is deprecated.');
        return null;
    }
}
`,
};

/**
 * Writes a small Administration with a public API snapshot below a new temporary folder and returns that folder.
 * Name a file below it as the `filename` of a test, so the rule reads this snapshot instead of the real one.
 */
function writeAdministration() {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'no-unguarded-deprecated-use-'));

    Object.entries(FILES).forEach(([file, content]) => {
        fs.mkdirSync(path.dirname(path.join(root, file)), { recursive: true });
        fs.writeFileSync(path.join(root, file), content);
    });

    return root;
}

module.exports = { writeAdministration };
