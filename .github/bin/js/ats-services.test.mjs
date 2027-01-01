import assert from 'node:assert/strict';
import { existsSync, mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { runContainers, serviceContainers, servicePaths, waitForServices } from './ats-services.mjs';

test('serviceContainers uses docker.io by default and respects custom registry mirrors', () => {
    const defaultContainers = serviceContainers();
    assert.deepEqual(
        defaultContainers.map((container) => container.args.at(-1)),
        ['docker.io/library/redis:alpine', 'docker.io/axllent/mailpit'],
    );

    const ecrContainers = serviceContainers('123456.dkr.ecr.eu-central-1.amazonaws.com/docker-hub');
    assert.deepEqual(
        ecrContainers.map((container) => container.args.at(-1)),
        [
            '123456.dkr.ecr.eu-central-1.amazonaws.com/docker-hub/library/redis:alpine',
            '123456.dkr.ecr.eu-central-1.amazonaws.com/docker-hub/axllent/mailpit',
        ],
    );
});

test('runContainers writes no failure marker when both containers start', async () => {
    const tempDir = mkdtempSync(join(tmpdir(), 'ats-services-ok-'));
    try {
        const started = [];
        const ok = await runContainers('docker.io', tempDir, async (args) => {
            started.push(args.at(-1));

            return true;
        });

        assert.equal(ok, true);
        assert.deepEqual(started, ['docker.io/library/redis:alpine', 'docker.io/axllent/mailpit']);
        assert.equal(existsSync(servicePaths(tempDir).failedMarker), false);
    } finally {
        rmSync(tempDir, { recursive: true, force: true });
    }
});

test('runContainers writes the failure marker when any container fails or throws', async () => {
    const tempDir = mkdtempSync(join(tmpdir(), 'ats-services-fail-'));
    try {
        const ok = await runContainers('docker.io', tempDir, async (args) => {
            if (args.includes('mailpit')) {
                return false;
            }

            return true;
        });

        assert.equal(ok, false);
        assert.equal(existsSync(servicePaths(tempDir).failedMarker), true);
    } finally {
        rmSync(tempDir, { recursive: true, force: true });
    }
});

test('waitForServices reports ready once probes pass', async () => {
    let checks = 0;
    let sleeps = 0;
    const result = await waitForServices({
        isReady: async () => {
            checks += 1;

            return checks === 3;
        },
        hasFailed: () => false,
        sleep: async () => {
            sleeps += 1;
        },
        maxAttempts: 5,
    });

    assert.deepEqual(result, { status: 'ready', attempts: 3 });
    assert.equal(sleeps, 2);
});

test('waitForServices fails immediately when the failure sentinel exists', async () => {
    let sleeps = 0;
    const result = await waitForServices({
        isReady: async () => false,
        hasFailed: () => true,
        sleep: async () => {
            sleeps += 1;
        },
        maxAttempts: 10,
    });

    assert.deepEqual(result, { status: 'failed', attempts: 1 });
    assert.equal(sleeps, 0);
});

test('waitForServices times out when neither readiness nor failure arrives', async () => {
    let sleeps = 0;
    const result = await waitForServices({
        isReady: async () => false,
        hasFailed: () => false,
        sleep: async () => {
            sleeps += 1;
        },
        maxAttempts: 4,
    });

    assert.deepEqual(result, { status: 'timeout', attempts: 4 });
    assert.equal(sleeps, 3);
});
