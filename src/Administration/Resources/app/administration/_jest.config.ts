/**
 * @sw-package framework
 */

/**
 * Jest configuration shared by Administration unit tests and Storefront administration tests.
 *
 * The test harness itself (environment, setup files, transforms, host module mapping) comes from the
 * extension-tooling factory, which extensions compose as well. This file adds what only the platform
 * runs: the Storefront roots, the specs and coverage of the build-time helpers such as
 * `vue-setup-transform`, CI reporting and coverage.
 */

// For a detailed explanation regarding each configuration property, visit:
// https://jestjs.io/docs/en/configuration.html
import type { Config } from 'jest';
import { existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { shopwareAdminJest } from './extension-tooling/jest.mjs';
import { isMajorRun, loadFeatureConfig } from './scripts/feature-flags';

const __dirname = dirname(fileURLToPath(import.meta.url));

process.env.PROJECT_ROOT = process.env.PROJECT_ROOT || process.env.INIT_CWD || '.';

process.env.JEST_CACHE_DIR = process.env.JEST_CACHE_DIR || '<rootDir>.jestcache';

const isCi = (() => {
    return process.argv.some((arg) => arg === '--ci');
})();
const isDocker = existsSync('/.dockerenv');

// The extension-tooling e2e specs scaffold a project and run the real vue-tsc/ESLint
// toolchain, so they are slow and turn red on any unrelated type or lint breakage.
// Gated to a dedicated nightly job (see admin.yml) instead of every pull request.
const runExtensionToolingE2e = process.env.EXTENSION_TOOLING_E2E === '1';

if (isCi) {
    // eslint-disable-next-line no-console
    console.info('Run Jest in CI mode');
} else {
    // eslint-disable-next-line no-console
    console.info('Run Jest in local mode');
}

// The reporter checks and rewrites only the deprecation baseline's markings for this run.
const deprecationBaselineReporter: [string, Record<string, unknown>] = [
    '<rootDir>/test/_helper_/deprecationBaselineReporter.js',
    {
        baselinePath: join(__dirname, 'src/core/deprecation-baseline.json'),
        run: isMajorRun(loadFeatureConfig(), process.env) ? 'major' : 'default',
        // A CI shard writes its used entries here, and `checkDeprecationBaselineShards.js` checks all shards together.
        shardUsedEntriesDirectory: isCi ? join(process.env.PROJECT_ROOT, '/build/artifacts/jest') : undefined,
    },
];

// Build and script specs that rely on the JSDOM/Shopware runtime harness rather than plain Node.
const TOOLING_HARNESS_SPECS = [
    'build/vite-plugins/shopware-setup-hmr/index.spec.ts',
    'build/vite-plugins/twigjs-plugin/index.spec.js',
    'build/vite-plugins/virtual-shopware-modules/definitions.spec.ts',
    'build/vue-setup-transform/jest-transformer.spec.ts',
    'scripts/codemods/sfc-migration/runtime-equivalence.spec.ts',
    'scripts/generate-public-api/compare-page/browser-report-store.spec.ts',
    'scripts/generate-public-api/compare-page/view/**/*.spec.ts',
    'scripts/generate-public-api/read/registries/runtime-registries.spec.ts',
    'scripts/generate-public-api/read/options/option-members.spec/runtime.spec.ts',
    'scripts/generate-public-api/read/admin-modules/runtime-routes.spec/**/*.spec.ts',
];

const sharedTestPathIgnorePatterns = [
    '/node_modules/',
    ...(runExtensionToolingE2e ? [] : ['<rootDir>/scripts/extensionTooling/e2e\\.spec/']),
];

function globToTestPathIgnorePattern(specGlob: string): string {
    const pattern = specGlob.replace(/[.+?^${}()|[\]\\]/g, '\\$&').replace(/\*\*\/|\*\*|\*/g, (token) => {
        if (token === '**/') {
            return '(?:.*/)?';
        }

        return token === '**' ? '.*' : '[^/]*';
    });

    return `<rootDir>/${pattern}$`;
}

const adminProject: Config = shopwareAdminJest({
    displayName: 'admin',
    rootDir: __dirname,
    roots: ['<rootDir>', '<rootDir>/../../../../Storefront/Resources/app/administration'],
    cacheDirectory: process.env.JEST_CACHE_DIR,
    globals: {
        projectRoot: process.env.PROJECT_ROOT,
    },
    clearMocks: true,
    restoreMocks: true,
    cache: true,
    extensionsToTreatAsEsm: ['.ts'],

    // Platform-only mappings, matched before the harness mappings of the factory.
    moduleNameMapper: {
        '^lodash-es/debounce$': '<rootDir>/test/_mocks_/lodash-es-debounce.js',
        '^@contentauth/c2pa-web/resources/c2pa\\.wasm\\?url$': '<rootDir>/test/_mocks_/c2pa-wasm-url.js',
        '^test(.*)$': '<rootDir>/test$1',
    },

    testMatch: [
        '<rootDir>/src/**/*.spec.js',
        '<rootDir>/src/**/*.spec.ts',
        '<rootDir>/src/**/*.spec/*.spec.js',
        '<rootDir>/src/**/*.spec/*.spec.ts',
        '<rootDir>/../../../../Storefront/Resources/app/administration/src/**/*.spec.js',
        '<rootDir>/../../../../Storefront/Resources/app/administration/src/**/*.spec.ts',
        '<rootDir>/../../../../Storefront/Resources/app/administration/src/**/*.spec/*.spec.js',
        '<rootDir>/../../../../Storefront/Resources/app/administration/src/**/*.spec/*.spec.ts',
        '<rootDir>/test/_helper_/**/*.spec.ts',
        '<rootDir>/test/_setup/**/*.spec.ts',
        '<rootDir>/test/transformer/**/*.spec.ts',
        '!<rootDir>/src/**/*.spec.vue2.js',
        ...TOOLING_HARNESS_SPECS.map((spec) => `<rootDir>/${spec}`),
    ],

    testPathIgnorePatterns: sharedTestPathIgnorePatterns,
});

// Pure Node project for eslint-rules, build plugins, and scripts that do not need JSDOM or Shopware setup.
const toolingProject: Config = {
    displayName: 'tooling',
    rootDir: __dirname,
    // Restrict hasteFS crawling and untested-file coverage scanning to tooling directories so Jest
    // does not re-index and double-instrument `src/` alongside `adminProject`.
    roots: [
        '<rootDir>/eslint-rules',
        '<rootDir>/build/vite-plugins',
        '<rootDir>/build/vue-setup-transform',
        '<rootDir>/scripts',
    ],
    testEnvironment: 'node',
    resolver: adminProject.resolver,
    moduleFileExtensions: adminProject.moduleFileExtensions,
    moduleDirectories: adminProject.moduleDirectories,
    moduleNameMapper: adminProject.moduleNameMapper,
    transform: adminProject.transform,
    transformIgnorePatterns: adminProject.transformIgnorePatterns,
    cache: true,
    cacheDirectory: process.env.JEST_CACHE_DIR,
    clearMocks: true,
    restoreMocks: true,
    extensionsToTreatAsEsm: ['.ts'],
    globals: {
        projectRoot: process.env.PROJECT_ROOT,
    },
    setupFilesAfterEnv: [require.resolve('jest-expect-message')],
    testMatch: [
        '<rootDir>/eslint-rules/**/*.spec.js',
        '<rootDir>/eslint-rules/**/*.spec.ts',
        '<rootDir>/build/vite-plugins/**/*.spec.ts',
        '<rootDir>/build/vite-plugins/**/*.spec.js',
        '<rootDir>/build/vue-setup-transform/**/*.spec.ts',
        '<rootDir>/scripts/**/*.spec.ts',
    ],
    testPathIgnorePatterns: [...sharedTestPathIgnorePatterns, ...TOOLING_HARNESS_SPECS.map(globToTestPathIgnorePattern)],
};

const config: Config = {
    rootDir: __dirname,

    // Worker configuration - prevent OOM kills while maximizing parallelism
    // Memory limit per worker to prevent SIGSEGV crashes from memory pressure
    workerIdleMemoryLimit: '1GB',
    // Full CPU parallelism can cause worker OOM kills in constrained CI/Docker runners.
    maxWorkers: process.env.JEST_MAX_WORKERS || (isDocker ? '100%' : '50%'),
    testTimeout: process.env.JEST_TEST_TIMEOUT ? Number(process.env.JEST_TEST_TIMEOUT) : isCi || isDocker ? 10000 : 5000,
    collectCoverage: isCi,

    // CI runs the suite in shards, see the `admin` job in `.github/workflows/admin.yml`.
    // Example: npm run unit -- --shard=1/4
    coverageDirectory: join(process.env.PROJECT_ROOT, '/build/artifacts/jest'),

    collectCoverageFrom: [
        'src/**/*.js',
        'src/**/*.ts',
        '!src/**/*.spec.js',
        '!src/**/*.spec/**',
        '!**/*.d.ts',
        '<rootDir>/../../../../Storefront/Resources/app/administration/src/**/*.js',
        '<rootDir>/../../../../Storefront/Resources/app/administration/src/**/*.ts',
        '!<rootDir>/../../../../Storefront/Resources/app/administration/src/**/*.spec.js',
        '!<rootDir>/../../../../Storefront/Resources/app/administration/src/**/*.spec/**',

        // Exception in the build dir for vite plugins
        'build/vite-plugins/**/*.ts',
        '!build/vite-plugins/**/*.spec.ts',
        'build/vue-setup-transform/**/*.ts',
        '!build/vue-setup-transform/**/*.spec.ts',
        '!build/vue-setup-transform/**/index.spec/**',

        // The extension tooling ships as production code (it runs in a shop via
        // composer/bin/console), so its coverage is measured like any other.
        // test-helpers.ts is fixture plumbing, not a covered source.
        'scripts/extensionTooling/**/*.ts',
        '!scripts/extensionTooling/**/*.spec.ts',
        '!scripts/extensionTooling/**/*.spec/**',
        '!scripts/extensionTooling/test-helpers.ts',
    ],

    // CI only uploads the Cobertura report, the HTML report is for local runs.
    coverageReporters: isCi ? ['text-summary', 'cobertura'] : ['text', 'cobertura', 'html-spa'],

    reporters: isCi
        ? [
              [
                  'jest-silent-reporter',
                  {
                      useDots: true,
                      showWarnings: true,
                      showPaths: true,
                  },
              ],
              [
                  'jest-junit',
                  {
                      suiteName: 'Shopware 6 Unit Tests',
                      outputDirectory: join(process.env.PROJECT_ROOT, '/build/artifacts/jest'),
                      outputName: 'administration.junit.xml',
                  },
              ],
              deprecationBaselineReporter,
          ]
        : ['default', '<rootDir>/test/_helper_/failedSpecFileReporter.js', deprecationBaselineReporter],

    projects: [adminProject, toolingProject],
};

export default config;
