/**
 * @sw-package framework
 */

import { runCheckCli } from '../check';
import { cleanupTempProject } from '../test-helpers';
import { captureConsole, createSetupProject } from '../setup.spec/fixtures';

describe('scripts/extensionTooling/check runCheckCli', () => {
    let projectRoot: string;
    let administrationRoot: string;

    beforeEach(() => {
        ({ projectRoot, administrationRoot } = createSetupProject('sw-tooling-check-'));
    });

    afterEach(() => {
        cleanupTempProject(projectRoot);
    });

    it.each([
        ['unknown flags', ['--nope'], 'Unknown option --nope'],
        ['--update-baseline together with --fix', ['--update-baseline', '--fix'], 'mutually exclusive'],
        ['a non-numeric --max-workers', ['--max-workers=abc'], '--max-workers must be a positive integer'],
    ])('rejects %s with exit 2', async (_case, flags, message) => {
        const { result, printed } = await captureConsole('error', () =>
            runCheckCli([...flags, `--project-root=${projectRoot}`, `--administration-root=${administrationRoot}`]),
        );

        expect(result).toBe(2);
        expect(printed).toContain(message);
    });

    it('prints help with exit 0 without running any check', async () => {
        const { result, printed } = await captureConsole('log', () => runCheckCli(['--help']));

        expect(result).toBe(0);
        expect(printed).toContain('composer admin:check-extensions -- [options]');
    });

    it('documents the layout flags so a Composer/Flex install can point at its shop root', async () => {
        const { printed } = await captureConsole('log', () => runCheckCli(['--help']));

        // These were internal (hidden) plumbing; a standard-install developer
        // needs them discoverable to run the tooling against a vendor/ layout.
        expect(printed).toContain('--project-root');
        expect(printed).toContain('--administration-root');
    });
});
