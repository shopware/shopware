import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import {
    type ChangedFile,
    createRestClient,
    type DomainConfig,
    MAX_CONTENT_REQUESTS,
    globToRegExp,
    labelPullRequestDomain,
    loadDomainConfig,
    markerSources,
    predictLabels,
    readPackageKey,
    voteOf,
} from './domain-label.ts';

const config = loadDomainConfig();
const ADMIN = 'src/Administration/Resources/app/administration/src';
const STOREFRONT = 'src/Storefront/Resources';

const labelsOf = (files: ChangedFile[], title = '', issueLabels: string[] = []) => {
    const prediction = predictLabels(files, config, title, issueLabels);

    return prediction.verdict === 'label' ? [...prediction.labels].sort() : prediction.verdict;
};

test('globs match whole paths, with ** spanning directories and * staying in one segment', () => {
    assert.ok(globToRegExp('changelog/**').test('changelog/_unreleased/a.md'));
    assert.ok(globToRegExp('**/*.md').test('README.md'));
    assert.ok(globToRegExp('**/*.md').test('src/Core/README.md'));
    assert.ok(!globToRegExp('**/*.md').test('src/Core/README.mdx'));
    assert.ok(globToRegExp('tests/*/Core/**').test('tests/unit/Core/Framework/ATest.php'));
    assert.ok(!globToRegExp('tests/*/Core/**').test('tests/unit/Storefront/Core/ATest.php'));
    assert.ok(globToRegExp('src/**/ContentSystem/**').test('src/Core/Checkout/Payment/ContentSystem/A.php'));
    assert.ok(globToRegExp('a/{b,c}/d').test('a/c/d'));
    assert.ok(!globToRegExp('a/b.c').test('a/bxc'));
});

test('the package marker is read from PHP attributes and JSDoc tags', () => {
    assert.equal(readPackageKey("<?php\n#[Package('fundamentals@after-sales')]\nclass A {}"), 'fundamentals@after-sales');
    assert.equal(readPackageKey('/**\n * @sw-package inventory\n */'), 'inventory');
    assert.equal(readPackageKey('{% block page %}{% endblock %}'), null);
});

test('an Administration module file falls back to the marker of its module index', () => {
    assert.deepEqual(markerSources('src/Core/Content/Product/ProductEntity.php'), [
        'src/Core/Content/Product/ProductEntity.php',
    ]);
    assert.deepEqual(markerSources(`${ADMIN}/module/sw-product/page/sw-product-detail/sw-product-detail.html.twig`), [
        `${ADMIN}/module/sw-product/index.ts`,
        `${ADMIN}/module/sw-product/index.js`,
    ]);
    assert.deepEqual(markerSources(`${ADMIN}/module/sw-product/index.ts`), [
        `${ADMIN}/module/sw-product/index.ts`,
        `${ADMIN}/module/sw-product/index.js`,
    ]);
    assert.deepEqual(markerSources(`${STOREFRONT}/app/storefront/src/scss/base.scss`), []);
});

test('the marker decides, unless a path rule overrides it', () => {
    assert.deepEqual(voteOf({ path: 'src/Core/Content/Product/A.php', packageKey: 'inventory' }, config), {
        path: 'src/Core/Content/Product/A.php',
        label: 'domain/inventory',
        weight: 3,
    });
    // Storefront resources are marked framework, but owned by Discovery.
    assert.equal(
        voteOf({ path: `${STOREFRONT}/app/storefront/src/a.js`, packageKey: 'framework' }, config)?.label,
        'domain/discovery',
    );
    assert.equal(
        voteOf({ path: `${STOREFRONT}/views/storefront/base.html.twig`, packageKey: null }, config)?.label,
        'domain/discovery',
    );
    assert.equal(
        voteOf({ path: `${STOREFRONT}/app/storefront/src/a.js`, packageKey: 'checkout' }, config)?.label,
        'domain/checkout',
    );
    // The customer account and checkout templates in the Storefront belong to Checkout.
    for (const path of [
        `${STOREFRONT}/views/storefront/page/account/index.html.twig`,
        `${STOREFRONT}/views/storefront/page/checkout/confirm/index.html.twig`,
        `${STOREFRONT}/views/storefront/component/checkout/offcanvas-cart.html.twig`,
        `${STOREFRONT}/views/storefront/component/line-item/line-item.html.twig`,
        `${STOREFRONT}/views/storefront/component/address/address-form.html.twig`,
        `${STOREFRONT}/views/storefront/component/payment/payment-method.html.twig`,
        `${STOREFRONT}/views/storefront/component/shipping/shipping-method.html.twig`,
        `${STOREFRONT}/app/storefront/src/plugin/checkout/checkout-customer-storage.plugin.js`,
        `${STOREFRONT}/app/storefront/src/plugin/offcanvas-cart/offcanvas-cart.plugin.js`,
        `${STOREFRONT}/app/storefront/src/plugin/address-manager/address-manager.plugin.js`,
        `${STOREFRONT}/app/storefront/src/plugin/address-search/address-search.plugin.js`,
        `${STOREFRONT}/app/storefront/src/scss/page/account/_order-detail.scss`,
        `${STOREFRONT}/app/storefront/src/scss/page/checkout/_cart.scss`,
        `${STOREFRONT}/app/storefront/src/scss/component/_line-item.scss`,
        `${STOREFRONT}/app/storefront/src/scss/component/_payment-method.scss`,
        `${STOREFRONT}/app/storefront/src/scss/component/_shipping-method.scss`,
        `${STOREFRONT}/app/storefront/src/scss/component/_address-manager.scss`,
    ]) {
        assert.equal(voteOf({ path, packageKey: null }, config)?.label, 'domain/checkout', path);
    }
    // Storefront PHP outside the resources keeps its marker.
    assert.equal(voteOf({ path: 'src/Storefront/Theme/A.php', packageKey: 'framework' }, config)?.label, 'domain/framework');
});

test('the App System, webhooks and services belong to service-enablement', () => {
    assert.equal(
        voteOf({ path: 'src/Core/Framework/App/AppService.php', packageKey: 'framework' }, config)?.label,
        'domain/service-enablement',
    );
    assert.equal(
        voteOf({ path: 'src/Core/Service/ServiceLifecycle.php', packageKey: 'framework' }, config)?.label,
        'domain/service-enablement',
    );
    assert.equal(
        voteOf({ path: 'tests/unit/Core/Framework/Webhook/ATest.php', packageKey: 'framework' }, config)?.weight,
        1,
    );
    // App code owned by another domain, such as app payments, keeps its marker.
    assert.equal(
        voteOf({ path: 'src/Core/Framework/App/Payment/A.php', packageKey: 'checkout' }, config)?.label,
        'domain/checkout',
    );
});

test('a change to setup or validate/fix tooling touchpoints adds dx-tooling-impact next to the domain', () => {
    const files = [{ path: 'src/Core/Maintenance/System/Command/SystemSetupCommand.php', packageKey: 'framework' }];
    assert.deepEqual(labelsOf(files), ['component/core', 'domain/framework', 'dx-tooling-impact']);
    // Paths the vote ignores still count, and the label alone is no domain.
    const prediction = predictLabels([], config, '', [], ['config/packages/shopware.yaml']);
    assert.deepEqual(prediction.verdict === 'label' && prediction.labels, ['dx-tooling-impact']);
    assert.equal(
        labelsOf([{ path: 'src/Core/Framework/A.php', packageKey: 'framework' }]).includes('dx-tooling-impact'),
        false,
    );
    for (const path of [
        'src/Core/Maintenance/User/Command/UserCreateCommand.php',
        'src/Core/Installer/Controller/ShopConfigurationController.php',
        'src/Storefront/Theme/Command/ThemeCompileCommand.php',
        'bin/console',
        'src/Administration/Resources/app/administration/extension-tooling/eslint.mjs',
        'src/Administration/Resources/app/administration/scripts/extensionTooling/check.ts',
        'src/Core/Framework/App/Manifest/Schema/manifest-3.0.xsd',
        'src/Core/Framework/App/Validation/AppValidator.php',
        'src/Storefront/Resources/Schema/AdminApi/theme.json',
    ]) {
        assert.ok(labelsOf([{ path, packageKey: 'framework' }]).includes('dx-tooling-impact'), path);
    }
    for (const path of ['composer.json', 'src/Administration/Resources/app/administration/eslint-rules/index.js']) {
        const extra = predictLabels([], config, '', [], [path]);
        assert.equal(extra.verdict === 'label' && extra.labels.includes('dx-tooling-impact'), false, path);
    }
});

test('ignored files, unknown keys and keys without a label do not vote', () => {
    assert.equal(voteOf({ path: 'changelog/_unreleased/a.md', packageKey: null }, config), null);
    assert.equal(
        voteOf({ path: 'src/Administration/Resources/app/administration/package.json', packageKey: null }, config),
        null,
    );
    assert.equal(voteOf({ path: 'src/Core/A.php', packageKey: 'innovation' }, config), null);
    assert.equal(voteOf({ path: 'src/Core/A.php', packageKey: 'unknown' }, config), null);
    assert.equal(voteOf({ path: 'src/Core/A.php', packageKey: null }, config), null);
});

test('translation files vote for discovery, weakly, so they only decide a translation-only change', () => {
    for (const path of [
        'src/Storefront/Resources/snippet/storefront.de.json',
        'src/Core/Framework/Resources/snippet/messages.de.base.json',
        `${ADMIN}/module/sw-product/snippet/de.json`,
        `${ADMIN}/app/snippet/en.json`,
    ]) {
        assert.deepEqual(voteOf({ path, packageKey: null }, config), { path, label: 'domain/discovery', weight: 0.5 }, path);
    }
    assert.deepEqual(
        predictLabels([{ path: 'src/Core/Framework/Resources/snippet/messages.de.base.json', packageKey: null }], config, '')
            .verdict,
        'label',
    );
    const feature = labelsOf([
        { path: `${ADMIN}/module/sw-product/page/sw-product-detail/index.ts`, packageKey: 'inventory' },
        { path: `${ADMIN}/module/sw-product/snippet/en.json`, packageKey: null },
        { path: `${ADMIN}/module/sw-product/snippet/de.json`, packageKey: null },
    ]);
    assert.equal(feature.includes('domain/discovery'), false);
});

test('the content system, the new canvas, belongs to discovery although it is marked framework', () => {
    for (const path of [
        'src/Core/Framework/ContentSystem/Mapping/Inline/InlineMappingInterpolator.php',
        'tests/integration/Core/Framework/ContentSystem/Mapping/ProductLayoutDataMappingTest.php',
        'src/Core/Framework/DependencyInjection/content-system.php',
    ]) {
        assert.equal(voteOf({ path, packageKey: 'framework' }, config)?.label, 'domain/discovery', path);
    }
    assert.equal(
        voteOf({ path: 'src/Core/Framework/Util/HtmlSanitizer.php', packageKey: 'framework' }, config)?.label,
        'domain/framework',
    );
});

test('files without a marker follow their owner in .codeowners', () => {
    assert.deepEqual(
        labelsOf([{ path: 'src/Core/Framework/Resources/views/documents/invoice.html.twig', packageKey: null }]),
        ['component/documents', 'domain/crm-after-sales'],
    );
    assert.deepEqual(
        labelsOf([
            {
                path: 'tests/integration/Core/Checkout/DocumentV2/Renderer/_snapshots/invoice-de.xml',
                packageKey: null,
            },
        ]),
        ['component/documents', 'domain/crm-after-sales'],
    );
    for (const path of [
        'src/Administration/Resources/app/administration/eslint.config.ts',
        'src/Administration/Resources/app/administration/extension-tooling/eslint.mjs',
    ]) {
        assert.equal(voteOf({ path, packageKey: 'admin' }, config)?.label, 'domain/framework', path);
    }
    // JSON is ignored elsewhere, but the usage data allow list decides what leaves the shop.
    assert.equal(
        voteOf({ path: 'src/Core/System/UsageData/usage-data-allow-list.json', packageKey: null }, config)?.label,
        'service/data-intelligence',
    );
});

test('tests and tooling weigh less than product code', () => {
    assert.equal(voteOf({ path: 'tests/unit/Core/ATest.php', packageKey: 'framework' }, config)?.weight, 1);
    assert.equal(voteOf({ path: `${ADMIN}/module/sw-product/a.spec.js`, packageKey: 'inventory' }, config)?.weight, 1);
    assert.equal(voteOf({ path: '.github/workflows/php.yml', packageKey: null }, config)?.weight, 1);
    // Tooling and acceptance tests may quote markers as strings; the path decides.
    // Product Operations owns .github/ (see .codeowners); bin/ stays developer tooling.
    assert.equal(
        voteOf({ path: '.github/bin/js/a.test.ts', packageKey: 'after-sales' }, config)?.label,
        'domain/product-ops',
    );
    assert.equal(voteOf({ path: 'bin/console', packageKey: null }, config)?.label, 'domain/dx-tools');
    assert.equal(voteOf({ path: 'src/Core/Content/Test/Product/A.php', packageKey: 'inventory' }, config)?.weight, 1);
    assert.equal(voteOf({ path: `${STOREFRONT}/app/storefront/build/a.test.ts`, packageKey: null }, config)?.weight, 1);
    assert.equal(
        voteOf({ path: 'tests/acceptance/tests/A.spec.ts', packageKey: null }, config)?.label,
        'domain/quality-ops',
    );
});

test('nothing is suggested without a vote', () => {
    assert.equal(labelsOf([]), 'unsure');
    assert.equal(labelsOf([{ path: 'README.md', packageKey: null }]), 'unsure');
    assert.equal(labelsOf([{ path: 'README.md', packageKey: null }], 'fix(core): typo'), 'unsure');
});

test('every domain close to the top one is suggested', () => {
    assert.deepEqual(
        labelsOf([
            { path: 'src/Core/Content/Product/A.php', packageKey: 'inventory' },
            { path: 'src/Core/Checkout/Cart/A.php', packageKey: 'checkout' },
            { path: 'src/Core/Framework/A.php', packageKey: 'framework' },
        ]).filter((label) => label.startsWith('domain/')),
        ['domain/checkout', 'domain/framework', 'domain/inventory'],
    );
});

test('the title scope adds a domain the files voted for, but never invents one', () => {
    const files = [
        { path: 'src/Core/Content/Flow/A.php', packageKey: 'after-sales' },
        { path: 'src/Core/Content/Flow/B.php', packageKey: 'after-sales' },
        { path: 'tests/unit/Core/Checkout/ATest.php', packageKey: 'checkout' },
    ];
    assert.deepEqual(labelsOf(files, 'test(checkout): assert the write errors'), [
        'component/core',
        'component/flowbuilder',
        'domain/checkout',
        'domain/crm-after-sales',
    ]);
    assert.deepEqual(labelsOf(files, 'test(core): assert the write errors'), [
        'component/flowbuilder',
        'domain/crm-after-sales',
    ]);
    assert.deepEqual(labelsOf(files, 'feat(cms): assert the write errors'), [
        'component/flowbuilder',
        'domain/crm-after-sales',
    ]);
    assert.deepEqual(
        labelsOf(files, 'fix(storefront, checkout)!: assert the write errors').includes('domain/checkout'),
        true,
    );
});

test('the domain labels of a closing issue are added to those of the files', () => {
    const files = [{ path: 'src/Core/Framework/A.php', packageKey: 'framework' }];
    assert.deepEqual(labelsOf(files, '', ['domain/discovery', 'bug', 'priority/high']), [
        'component/core',
        'domain/discovery',
        'domain/framework',
    ]);
    // The issue's component stands for its domain; the files' domain keeps its own.
    assert.deepEqual(labelsOf(files, '', ['domain/discovery', 'component/media']), [
        'component/core',
        'component/media',
        'domain/discovery',
        'domain/framework',
    ]);
    assert.deepEqual(labelsOf(files, '', ['domain/framework', 'component/administration']), [
        'component/administration',
        'domain/framework',
    ]);
    assert.deepEqual(labelsOf([], '', ['domain/checkout', 'domain/discovery']), ['domain/checkout', 'domain/discovery']);
    // An issue without a domain label leaves the decision to the files.
    assert.deepEqual(labelsOf(files, '', ['bug', 'component/media']), ['component/core', 'domain/framework']);
});

test('the title scope decides when no file voted', () => {
    assert.deepEqual(labelsOf([{ path: 'README.md', packageKey: null }], 'docs(checkout): explain the cart'), [
        'domain/checkout',
    ]);
});

test('the second label is added when it has at least half the weight of the top one', () => {
    const top = [
        { path: 'src/Core/Checkout/Cart/A.php', packageKey: 'checkout' },
        { path: 'src/Core/Checkout/Cart/B.php', packageKey: 'checkout' },
    ];
    assert.deepEqual(labelsOf([...top, { path: 'src/Core/Content/Product/A.php', packageKey: 'inventory' }]), [
        'component/cart',
        'component/inventory-products',
        'domain/checkout',
        'domain/inventory',
    ]);
    assert.deepEqual(labelsOf([...top, { path: 'tests/unit/Core/Content/ATest.php', packageKey: 'inventory' }]), [
        'component/cart',
        'domain/checkout',
    ]);
});

test('domain/framework always gets its layer component, other domains a component only with a clear majority', () => {
    assert.deepEqual(labelsOf([{ path: 'src/Core/Checkout/Cart/A.php', packageKey: 'framework' }]), [
        'component/core',
        'domain/framework',
    ]);
    assert.deepEqual(labelsOf([{ path: 'tests/unit/Storefront/ATest.php', packageKey: 'framework' }]), [
        'component/storefront',
        'domain/framework',
    ]);
    assert.deepEqual(
        labelsOf([
            { path: 'src/Core/Checkout/Cart/A.php', packageKey: 'checkout' },
            { path: 'src/Core/Checkout/Order/A.php', packageKey: 'checkout' },
            { path: 'src/Core/Checkout/Payment/A.php', packageKey: 'checkout' },
        ]),
        ['component/core', 'domain/checkout'],
    );
    assert.deepEqual(labelsOf([{ path: 'tests/acceptance/tests/A.spec.ts', packageKey: null }]), ['domain/quality-ops']);
});

/**
 * Real pull requests, frozen: title, changed files and the package marker each file had at the head commit.
 * `expected` is what the labeler must suggest, `triaged` what a human set. Where their domains differ,
 * `note` says why the rules are right, so a rule change that moves a result has to be argued for.
 * To add a pull request, record its files and markers the same way and review the expectation by hand.
 */
type SamplePullRequest = {
    number: number;
    title: string;
    triaged: string[];
    expected: string[] | 'unsure';
    note?: string;
    /** Labels of the issues the pull request closes. */
    issueLabels?: string[];
    files: ChangedFile[];
};

const samples = JSON.parse(
    readFileSync(new URL('./fixtures/domain-label-pull-requests.json', import.meta.url), 'utf8'),
) as SamplePullRequest[];

const domainsOf = (labels: string[] | 'unsure') =>
    labels === 'unsure' ? [] : labels.filter((label) => !label.startsWith('component/'));

test('the sample pull requests get the expected labels', () => {
    assert.ok(samples.length >= 70);
    for (const { number, title, files, expected, issueLabels } of samples) {
        assert.deepEqual(labelsOf(files, title, issueLabels), expected, `pull request ${number}`);
    }
});

test('every sample that differs from the triaged domains says why', () => {
    for (const { number, triaged, expected, note } of samples) {
        if (domainsOf(expected).join() !== domainsOf(triaged).join()) {
            assert.ok(note, `pull request ${number} needs a note`);
        }
    }
});

test('every label in the config is a known label', () => {
    const known = new Set(config.labels);
    for (const label of Object.values(config.packages)) {
        assert.ok(label === null || known.has(label), `package label ${label}`);
    }
    for (const [scope, label] of Object.entries(config.scopes)) {
        assert.ok(known.has(label), `scope ${scope} label ${label}`);
    }
    for (const rule of config.pathRules) {
        assert.ok(known.has(rule.label), `path rule label ${rule.label}`);
    }
    for (const rule of [...config.componentRules, ...config.layerComponents]) {
        assert.ok(rule.component.startsWith('component/'), rule.component);
    }
});

test('the package table in DOMAINS.md matches the config', () => {
    const domains = readFileSync(
        new URL('../../../.agents/skills/sw-triage/references/DOMAINS.md', import.meta.url),
        'utf8',
    );
    const rows = [...domains.matchAll(/^\| `([^`]+)` \| (?:`([^`]+)`|\(no label\)) \|/gm)];
    assert.deepEqual(Object.fromEntries(rows.map(([, key, label]) => [key, label ?? null])), config.packages);
});

type Call = { method: string; options: Record<string, unknown> };

function toolkit({
    labels = [] as string[],
    files = [] as { filename: string; status: string }[],
    contents = {} as Record<string, string>,
    apply = false,
    title = 'fix: something',
    closingIssues = [] as { number: number; labels: string[] }[],
    domainConfig = config as DomainConfig,
} = {}) {
    const calls: Call[] = [];
    const summary: string[] = [];
    const core = {
        info: () => {},
        summary: {
            addRaw(text: string) {
                summary.push(text);
                return core.summary;
            },
            write: async () => undefined,
        },
    };
    const github = {
        graphql: async <T>() =>
            ({
                repository: {
                    pullRequest: {
                        closingIssuesReferences: {
                            nodes: closingIssues.map(({ number, labels }) => ({
                                number,
                                labels: { nodes: labels.map((name) => ({ name })) },
                            })),
                        },
                    },
                },
            }) as T,
        paginate: async <T>(_method: unknown, options: Record<string, unknown>) => {
            calls.push({ method: 'listFiles', options });
            return files as T[];
        },
        rest: {
            pulls: { listFiles: {} },
            repos: {
                getContent: async (options: { path: string; ref: string }) => {
                    calls.push({ method: 'getContent', options });
                    const content = contents[`${options.ref}:${options.path}`];
                    if (content === undefined) {
                        throw Object.assign(new Error('Not Found'), { status: 404 });
                    }
                    return { data: content };
                },
            },
            issues: {
                listLabelsOnIssue: async () => ({ data: labels.map((name) => ({ name })) }),
                addLabels: async (options: Record<string, unknown>) => {
                    calls.push({ method: 'addLabels', options });
                },
            },
        },
    };
    const context = {
        repo: { owner: 'shopware', repo: 'shopware' },
        payload: { pull_request: { number: 7, title, head: { sha: 'head' }, base: { sha: 'base' } } },
    };

    return { calls, summary, run: () => labelPullRequestDomain({ github, core, context, apply, config: domainConfig }) };
}

const product = { filename: 'src/Core/Content/Product/A.php', status: 'modified' };
const productContent = { 'head:src/Core/Content/Product/A.php': "#[Package('inventory')]" };

test('a pull request that already has a domain label is left alone', async () => {
    const { calls, run } = toolkit({ labels: ['domain/checkout'], files: [product], contents: productContent, apply: true });

    assert.deepEqual(await run(), { action: 'skip', reason: 'already labelled domain/checkout' });
    assert.deepEqual(calls, []);
});

test('a dry run reports the labels without adding them', async () => {
    const { calls, summary, run } = toolkit({ labels: ['bug'], files: [product], contents: productContent });

    const result = await run();
    assert.equal(result.action, 'dry-run');
    assert.ok(!calls.some((call) => call.method === 'addLabels'));
    assert.match(summary.join(''), /\[dry run\] suggests domain\/inventory, component\/inventory-products/);
});

test('apply mode adds the suggested labels', async () => {
    const { calls, run } = toolkit({ files: [product], contents: productContent, apply: true });

    await run();
    assert.deepEqual(calls.find((call) => call.method === 'addLabels')?.options, {
        owner: 'shopware',
        repo: 'shopware',
        issue_number: 7,
        labels: ['domain/inventory', 'component/inventory-products'],
    });
});

test('apply mode adds nothing when unsure', async () => {
    const { calls, run } = toolkit({ files: [{ filename: 'src/Core/A.php', status: 'added' }], apply: true });

    const result = await run();
    assert.equal(result.action === 'apply' && result.prediction.verdict, 'unsure');
    assert.ok(!calls.some((call) => call.method === 'addLabels'));
});

test('markers are read at the head commit, deleted files at the base, module markers once', async () => {
    const module = `${ADMIN}/module/sw-order`;
    const { calls, run } = toolkit({
        files: [
            { filename: 'src/Core/Checkout/Cart/Old.php', status: 'removed' },
            { filename: `${module}/page/a.html.twig`, status: 'modified' },
            { filename: `${module}/page/b.html.twig`, status: 'modified' },
            { filename: 'changelog/_unreleased/a.md', status: 'added' },
        ],
        contents: {
            'base:src/Core/Checkout/Cart/Old.php': "#[Package('checkout')]",
            [`head:${module}/index.ts`]: '/** @sw-package checkout */',
        },
    });

    const result = await run();
    assert.deepEqual(result.action === 'dry-run' && result.prediction.votes, { 'domain/checkout': 9 });
    assert.deepEqual(
        calls.filter((call) => call.method === 'getContent').map(({ options }) => `${options.ref}:${options.path}`),
        ['base:src/Core/Checkout/Cart/Old.php', `head:${module}/index.ts`],
    );
});

test('reads stop at the request budget, later files vote by path only', async () => {
    const files = Array.from({ length: MAX_CONTENT_REQUESTS + 2 }, (_, index) => ({
        filename: `src/Core/Content/Product/A${index}.php`,
        status: 'modified',
    }));
    const contents = Object.fromEntries(files.map(({ filename }) => [`head:${filename}`, "#[Package('inventory')]"]));
    const { calls, run } = toolkit({ files, contents });

    const result = await run();
    assert.equal(calls.filter((call) => call.method === 'getContent').length, MAX_CONTENT_REQUESTS);
    assert.deepEqual(result.action === 'dry-run' && result.prediction.votes, {
        'domain/inventory': MAX_CONTENT_REQUESTS * 3,
    });
});

test('the pull request title reaches the prediction', async () => {
    const { run } = toolkit({
        files: [{ filename: 'docs/a.md', status: 'added' }],
        title: 'docs(checkout): explain the cart',
    });

    const result = await run();
    assert.deepEqual(result.action === 'dry-run' && result.prediction.verdict === 'label' && result.prediction.labels, [
        'domain/checkout',
    ]);
});

test('a dry run predicts for a labelled pull request too and names its labels', async () => {
    const { calls, summary, run } = toolkit({ labels: ['domain/checkout'], files: [product], contents: productContent });

    const result = await run();
    assert.equal(result.action, 'dry-run');
    assert.ok(!calls.some((call) => call.method === 'addLabels'));
    assert.match(summary.join(''), /labelled domain\/checkout/);
});

test('the dry-run client pages through the files, reads raw content and never adds labels', async () => {
    const requested: { url: string; accept: string }[] = [];
    const file = (index: number) => ({ filename: `src/A${index}.php`, status: 'modified' });
    const client = createRestClient('token', async (url, { headers }) => {
        requested.push({ url, accept: headers.Accept });
        if (url.includes('/contents/')) {
            return url.includes('Missing')
                ? { ok: false, status: 404, json: async () => ({}), text: async () => '' }
                : { ok: true, status: 200, json: async () => ({}), text: async () => "#[Package('checkout')]" };
        }
        const page = Number(new URL(url).searchParams.get('page'));
        const files = page === 1 ? Array.from({ length: 100 }, (_, i) => file(i)) : [file(100)];

        return { ok: true, status: 200, json: async () => files, text: async () => '' };
    });

    const files = await client.paginate(client.rest.pulls.listFiles, { owner: 'o', repo: 'r', pull_number: 1 });
    assert.equal(files.length, 101);

    const { data } = await client.rest.repos.getContent({ owner: 'o', repo: 'r', path: 'src/A b.php', ref: 'sha' });
    assert.equal(data, "#[Package('checkout')]");
    assert.equal(requested.at(-1)?.url, 'https://api.github.com/repos/o/r/contents/src/A%20b.php?ref=sha');
    assert.equal(requested.at(-1)?.accept, 'application/vnd.github.raw');

    await assert.rejects(client.rest.repos.getContent({ owner: 'o', repo: 'r', path: 'Missing.php', ref: 'sha' }), {
        status: 404,
    });
    assert.throws(() => client.rest.issues.addLabels());
});

test('the labels of closing issues reach the prediction and the summary', async () => {
    const { summary, run } = toolkit({
        files: [product],
        contents: productContent,
        closingIssues: [{ number: 42, labels: ['domain/discovery', 'bug'] }],
    });

    const result = await run();
    assert.deepEqual(result.action === 'dry-run' && result.prediction.verdict === 'label' && result.prediction.labels, [
        'domain/discovery',
        'domain/inventory',
        'component/inventory-products',
    ]);
    assert.match(summary.join(''), /from closing issue #42/);
});

test('the dry-run client posts GraphQL queries and reports their errors', async () => {
    const answers = [
        { ok: true, status: 200, body: { data: { viewer: 'me' } } },
        { ok: true, status: 200, body: { errors: [{ message: 'bad field' }] } },
    ];
    const sent: { method?: string; body?: string }[] = [];
    const client = createRestClient('token', async (_url, init) => {
        sent.push(init);
        const { ok, status, body } = answers.shift()!;

        return { ok, status, json: async () => body, text: async () => '' };
    });

    assert.deepEqual(await client.graphql('query { viewer }', { a: 1 }), { viewer: 'me' });
    assert.deepEqual(sent[0], {
        method: 'POST',
        body: JSON.stringify({ query: 'query { viewer }', variables: { a: 1 } }),
        headers: { Authorization: 'Bearer token', 'Content-Type': 'application/json' },
    });
    await assert.rejects(client.graphql('query { x }', {}), /bad field/);
});
