/**
 * Starts the Redis and Mailpit sidecar containers in parallel in the background so their
 * Docker image pulls overlap with Shopware setup, then waits for both to become ready.
 * Plain ESM (.mjs) because `start` runs before actions/setup-node on the runner's default Node.
 * Called by .github/actions/ats.
 */

import { spawn, spawnSync } from 'node:child_process';
import { closeSync, existsSync, openSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const PROBE_TIMEOUT_MS = 2000;

export const servicePaths = (runnerTemp) => ({
    logFile: join(runnerTemp, 'ats-services.log'),
    failedMarker: join(runnerTemp, 'ats-services-failed'),
});

export const serviceContainers = (registry = 'docker.io') => [
    {
        name: 'redis',
        args: [
            'run',
            '--name',
            'redis',
            '-p',
            '6379:6379',
            '-d',
            `${registry}/library/redis:alpine`,
        ],
    },
    {
        name: 'mailpit',
        args: [
            'run',
            '--name',
            'mailpit',
            '-p',
            '1025:1025',
            '-p',
            '8025:8025',
            '-d',
            `${registry}/axllent/mailpit`,
        ],
    },
];

export const runContainers = async (registry, runnerTemp, launch) => {
    const { failedMarker } = servicePaths(runnerTemp);
    const results = await Promise.all(
        serviceContainers(registry).map(async (container) => {
            try {
                return await launch(container.args);
            } catch (error) {
                console.error(
                    `Failed to start ${container.name}: ${error instanceof Error ? error.message : String(error)}`,
                );

                return false;
            }
        }),
    );

    if (results.every(Boolean)) {
        return true;
    }

    writeFileSync(failedMarker, '');

    return false;
};

export const waitForServices = async ({ isReady, hasFailed, sleep, maxAttempts = 300, intervalMs = 200 }) => {
    for (let attempt = 1; attempt <= maxAttempts; attempt += 1) {
        if (await isReady()) {
            return { status: 'ready', attempts: attempt };
        }

        if (hasFailed()) {
            return { status: 'failed', attempts: attempt };
        }

        if (attempt < maxAttempts) {
            await sleep(intervalMs);
        }
    }

    return { status: 'timeout', attempts: maxAttempts };
};

const requireRunnerTemp = () => {
    const runnerTemp = process.env.RUNNER_TEMP;
    if (!runnerTemp) {
        throw new Error('RUNNER_TEMP is not set.');
    }

    return runnerTemp;
};

const spawnDocker = (args) =>
    new Promise((resolve) => {
        const child = spawn('docker', args, { stdio: 'inherit' });
        child.on('error', (error) => {
            console.error(error.message);
            resolve(false);
        });
        child.on('exit', (code) => {
            resolve(code === 0);
        });
    });

const startDetached = () => {
    const runnerTemp = requireRunnerTemp();
    const { logFile, failedMarker } = servicePaths(runnerTemp);
    rmSync(failedMarker, { force: true });
    rmSync(logFile, { force: true });

    const logFd = openSync(logFile, 'a');
    const childEnv = { ...process.env };
    // Detach from the runner's process tracker so background pulls survive this step.
    delete childEnv.RUNNER_TRACKING_ID;

    try {
        const child = spawn(process.execPath, [fileURLToPath(import.meta.url), 'run'], {
            detached: true,
            stdio: ['ignore', logFd, logFd],
            env: childEnv,
        });
        child.unref();
    } finally {
        closeSync(logFd);
    }
};

const printFileIfPresent = (filePath) => {
    try {
        process.stderr.write(readFileSync(filePath, 'utf8'));
    } catch {
        // Diagnostics only: log file may not exist yet.
    }
};

const printContainerLogs = (containerName) => {
    spawnSync('docker', ['logs', containerName], { stdio: 'inherit', timeout: 5000 });
};

const checkServicesReady = async () => {
    const redis = spawnSync(
        'docker',
        [
            'exec',
            'redis',
            'redis-cli',
            'ping',
        ],
        {
            stdio: 'ignore',
            timeout: PROBE_TIMEOUT_MS,
        },
    );
    if (redis.error || redis.status !== 0) {
        return false;
    }

    try {
        const response = await fetch('http://127.0.0.1:8025/api/v1/info', {
            signal: AbortSignal.timeout(PROBE_TIMEOUT_MS),
        });

        return response.ok;
    } catch {
        return false;
    }
};

const runWait = async () => {
    const runnerTemp = requireRunnerTemp();
    const { logFile, failedMarker } = servicePaths(runnerTemp);
    const result = await waitForServices({
        isReady: checkServicesReady,
        hasFailed: () => existsSync(failedMarker),
        sleep: (ms) => new Promise((resolve) => setTimeout(resolve, ms)),
    });

    if (result.status === 'ready') {
        console.log('Redis and Mailpit are ready');

        return;
    }

    if (result.status === 'failed') {
        console.error('::error::Failed to start redis or mailpit containers');
        printFileIfPresent(logFile);
        process.exit(1);
    }

    console.error('::error::Redis or Mailpit did not become ready in time');
    printFileIfPresent(logFile);
    printContainerLogs('redis');
    printContainerLogs('mailpit');
    process.exit(1);
};

if (import.meta.url === `file://${process.argv[1]}`) {
    const [command] = process.argv.slice(2);

    if (command === 'start') {
        startDetached();
    } else if (command === 'run') {
        const runnerTemp = requireRunnerTemp();
        const registry = process.env.DOCKER_HUB_REGISTRY || 'docker.io';
        const ok = await runContainers(registry, runnerTemp, spawnDocker);
        if (!ok) {
            process.exit(1);
        }
    } else if (command === 'wait') {
        await runWait();
    } else {
        process.stderr.write('usage: ats-services.mjs start | run | wait\n');
        process.exit(2);
    }
}
