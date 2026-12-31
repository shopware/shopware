/**
 * @sw-package framework
 */

import { copyFileSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import coreBaseline from 'src/core/deprecation-baseline.json';
import { currentRun, resetBaseline } from '../deprecationBaseline';
import { endDeprecationLog, startDeprecationLog } from '../deprecations';
import {
    startCollectingUsedBaselineEntries,
    stopCollectingUsedBaselineEntries,
    usedBaselineEntries,
} from '../usedBaselineEntries';
import oldFunction from '../_fixtures/deprecations/oldFunction';
import {
    failureOfEndDeprecationLog,
    ignoreBaselineUpdateRun,
    messageThrownBy,
    oldFunctionMessage,
    useBaselineUpdateRun,
    useSpecPath,
} from './deprecations-test-setup';

const repositoryPath = resolve(__dirname, '../../..', '../../../../..');
const extensionSpecPath = resolve(
    repositoryPath,
    'custom/plugins/SwagExample/src/Resources/app/administration/src/example.spec.ts',
);

const updateCommand = 'composer admin:test-extensions -- --only=<extension>';

/**
 * A core deprecation the specs add to the loaded `src/core/deprecation-baseline.json`, so it is core's debt whatever
 * debt core still has. The setup loads the helpers that read the file before this spec, so a `jest.mock()` of it
 * would not reach them.
 */
const coreDebtMessage = 'coreFunction() is deprecated.';

// The folder of the extension the specs stand in for, see `createExtension()`.
let extensionRoot: string;

/**
 * Creates the extension the specs stand in for in a temporary folder, outside the Administration like the files of
 * an extension: its `caller.js`, and the baseline `useExtensionBaseline()` writes beside it. Returns its folder.
 */
function createExtension(): string {
    const root = mkdtempSync(join(tmpdir(), 'extension-deprecation-baseline-'));
    copyFileSync(require.resolve('../_fixtures/deprecations/extensionCaller'), join(root, 'caller.js'));

    return root;
}

/**
 * Makes this run the run of the extension on `extension-tooling/jest.mjs`, with `baseline` as its baseline file,
 * or without one before its first update run.
 *
 * @example
 * useExtensionBaseline({ 'oldFunction() is deprecated.': { 'caller.js': ['default', 'major'] } });
 */
function useExtensionBaseline(baseline?: object): void {
    const baselinePath = join(extensionRoot, '.shopware-admin-deprecation-baseline.json');

    if (baseline === undefined) {
        rmSync(baselinePath, { force: true });
    } else {
        writeFileSync(baselinePath, JSON.stringify(baseline));
    }

    jest.replaceProperty(process, 'env', {
        ...process.env,
        SHOPWARE_ADMIN_EXTENSION_DEPRECATION_BASELINE: baselinePath,
        SHOPWARE_ADMIN_EXTENSION_DEPRECATION_UPDATE_COMMAND: updateCommand,
    });
    resetBaseline();
}

/**
 * Calls `oldFunction()` through `caller.js` of the extension, so the usage site is a file of the extension.
 *
 * @example
 * callFromExtension();
 */
function callFromExtension(): void {
    jest.requireActual<(deprecatedFunction: () => void) => void>(join(extensionRoot, 'caller.js'))(oldFunction);
}

/**
 * Runs `callback` between two tests, where no test records deprecations, like a spec file importing modules.
 *
 * @example
 * const failure = outsideTest(() => callFromExtension());
 */
function outsideTest(callback: () => void): string {
    endDeprecationLog();

    try {
        return messageThrownBy(callback);
    } finally {
        startDeprecationLog();
    }
}

/**
 * Runs `callback` between two tests like `outsideTest()`, and returns what it throws instead of only its message.
 *
 * @example
 * const error = thrownOutsideTest(() => callFromExtension()) as Error;
 */
function thrownOutsideTest(callback: () => void): unknown {
    endDeprecationLog();

    try {
        callback();

        return undefined;
    } catch (error) {
        return error;
    } finally {
        startDeprecationLog();
    }
}

/**
 * An extension on the shared Jest config fails on the deprecations it does not assert, unless its own baseline
 * lists them.
 * @behavior
 * @see adr/2026-12-15-administration-extension-deprecation-baseline.md
 */
describe('test/_helper_/deprecations - extension deprecation baseline', () => {
    beforeAll(() => {
        extensionRoot = createExtension();
        (coreBaseline as Record<string, unknown>)[coreDebtMessage] = { 'sw-page': ['default', 'major'] };
    });

    beforeEach(() => {
        ignoreBaselineUpdateRun();
        useSpecPath(extensionSpecPath);
        resetBaseline();
        startCollectingUsedBaselineEntries();
    });

    afterAll(() => {
        stopCollectingUsedBaselineEntries();
        rmSync(extensionRoot, { recursive: true, force: true });
        delete (coreBaseline as Record<string, unknown>)[coreDebtMessage];
    });

    describe('in a test', () => {
        /** @behavior */
        it('fails on an unasserted deprecation the baseline does not list', () => {
            useExtensionBaseline({});

            callFromExtension();

            expect(failureOfEndDeprecationLog()).toContain(`1. ${oldFunctionMessage}`);
        });

        /** @behavior */
        it('fails on an unasserted deprecation before the extension has a baseline file', () => {
            useExtensionBaseline();

            callFromExtension();

            expect(failureOfEndDeprecationLog()).toContain(`1. ${oldFunctionMessage}`);
        });

        /** @characterization */
        it('names the update run in the failure', () => {
            useExtensionBaseline({});

            callFromExtension();

            expect(failureOfEndDeprecationLog()).toContain(`DEPRECATION_BASELINE=update ${updateCommand}\n`);
        });

        /**
         * A failure names the usage the way the baseline lists it, so it can be added to the baseline by hand.
         * @characterization
         */
        it('names a file of the extension by its path in the baseline', () => {
            useExtensionBaseline({});

            callFromExtension();

            expect(failureOfEndDeprecationLog()).toContain(`${oldFunctionMessage}\n   used in caller.js`);
        });

        /** @characterization */
        it('lets a usage pass that the baseline lists by its path in the extension', () => {
            useExtensionBaseline({ [oldFunctionMessage]: { 'caller.js': [currentRun()] } });

            callFromExtension();

            expect(failureOfEndDeprecationLog()).toBe('');
            expect(usedBaselineEntries()).toEqual([[oldFunctionMessage, 'caller.js']]);
        });

        /** @characterization */
        it('lets core debt pass without listing it in the extension baseline', () => {
            useExtensionBaseline({});

            Shopware.Feature.triggerDeprecationOrThrow('V6_9_0_0', coreDebtMessage);

            expect(failureOfEndDeprecationLog()).toBe('');
        });

        /** @characterization */
        it('keeps core debt out of the extension baseline in an update run', () => {
            useExtensionBaseline({});
            useBaselineUpdateRun();

            Shopware.Feature.triggerDeprecationOrThrow('V6_9_0_0', coreDebtMessage);

            expect(failureOfEndDeprecationLog()).toBe('');
            expect(usedBaselineEntries()).toEqual([]);
        });

        /** @characterization */
        it('lists every unasserted usage of the extension in an update run', () => {
            useExtensionBaseline();
            useBaselineUpdateRun();

            callFromExtension();

            expect(failureOfEndDeprecationLog()).toBe('');
            expect(usedBaselineEntries()).toEqual([[oldFunctionMessage, 'caller.js']]);
        });
    });

    describe('outside a test, while the major is inactive', () => {
        /**
         * A spec file that imports a module calling `Feature.silence()`, as in
         * `export const state = Shopware.Feature.silence('V6_8_0_0', () => Shopware.State);`.
         * @characterization
         */
        it('keeps a silenced usage out of the baseline in an update run', () => {
            useExtensionBaseline({});
            useBaselineUpdateRun();

            expect(outsideTest(() => Shopware.Feature.silence('V7_0_0_0', callFromExtension))).toBe('');
            expect(usedBaselineEntries()).toEqual([]);
        });
    });

    describe('outside a test, once the major is active', () => {
        /** @characterization */
        it.activeFeatureFlags(['v7.0.0.0'])('lets a usage the baseline lists pass instead of throwing', () => {
            useExtensionBaseline({ [oldFunctionMessage]: { 'caller.js': [currentRun()] } });

            expect(outsideTest(callFromExtension)).toBe('');
            expect(usedBaselineEntries()).toEqual([[oldFunctionMessage, 'caller.js']]);
        });

        /** @characterization */
        it.activeFeatureFlags(['v7.0.0.0'])('lists the usage in an update run instead of throwing', () => {
            useExtensionBaseline({});
            useBaselineUpdateRun();

            expect(outsideTest(callFromExtension)).toBe('');
            expect(usedBaselineEntries()).toEqual([[oldFunctionMessage, 'caller.js']]);
        });

        /** @characterization */
        it.activeFeatureFlags(['v7.0.0.0'])(
            'still throws for a usage the baseline does not list, naming the update run',
            () => {
                useExtensionBaseline({ [oldFunctionMessage]: { 'other.js': [currentRun()] } });

                expect(outsideTest(callFromExtension)).toBe(
                    [
                        `Tried to access deprecated functionality: ${oldFunctionMessage}`,
                        'To fix it later, add it to the deprecation baseline with a full run:',
                        `    DEPRECATION_BASELINE=update ${updateCommand}`,
                    ].join('\n'),
                );
            },
        );

        /**
         * A message such as `$&` must not read as a replacement pattern when the hint is spliced into the stack.
         * @characterization
         */
        it.activeFeatureFlags(['v7.0.0.0'])('adds the update hint to the stack, keeping the message as it is', () => {
            const message = 'oldFunction($&) is deprecated.';
            useExtensionBaseline({});

            const error = thrownOutsideTest(() => Shopware.Feature.triggerDeprecationOrThrow('V7_0_0_0', message));

            expect((error as Error).stack).toContain(
                [
                    `Tried to access deprecated functionality: ${message}`,
                    'To fix it later, add it to the deprecation baseline with a full run:',
                    `    DEPRECATION_BASELINE=update ${updateCommand}`,
                ].join('\n'),
            );
        });

        /** @characterization */
        it.activeFeatureFlags(['v7.0.0.0'])('still throws in the run of an extension outside the shared Jest config', () => {
            expect(outsideTest(() => oldFunction())).toBe(`Tried to access deprecated functionality: ${oldFunctionMessage}`);
        });
    });
});
