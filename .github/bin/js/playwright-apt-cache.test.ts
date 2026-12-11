import assert from 'node:assert/strict';
import { test } from 'node:test';
import { cacheKeyParts, packageFiles } from './playwright-apt-cache.ts';

const LOCKFILE = { packages: { 'node_modules/playwright-core': { version: '1.62.1' } } };
const HOSTED = { ImageOS: 'ubuntu24', ImageVersion: '20261129.29.1' };

test('cacheKeyParts returns the Playwright version and the runner image', () => {
    assert.deepEqual(cacheKeyParts(LOCKFILE, HOSTED), {
        version: '1.62.1',
        image: 'ubuntu24',
        'image-version': '20261129.29.1',
    });
});

test('cacheKeyParts fails when the lockfile has no playwright-core package', () => {
    assert.throws(() => cacheKeyParts({ packages: {} }, HOSTED), /no node_modules\/playwright-core package/);
    assert.throws(() => cacheKeyParts({}, HOSTED), /no node_modules\/playwright-core package/);
});

test('cacheKeyParts fails when the runner image is unknown', () => {
    assert.throws(() => cacheKeyParts(LOCKFILE, {}), /not a hosted runner/);
    assert.throws(() => cacheKeyParts(LOCKFILE, { ImageOS: 'ubuntu24' }), /not a hosted runner/);
    assert.throws(() => cacheKeyParts(LOCKFILE, { ImageOS: 'ubuntu24', ImageVersion: '' }), /not a hosted runner/);
});

test('packageFiles keeps only the packages, sorted', () => {
    assert.deepEqual(
        packageFiles([
            'lock',
            'libnss3_3.98.deb',
            'partial',
            'fonts-liberation_2.1.deb',
        ]),
        [
            'fonts-liberation_2.1.deb',
            'libnss3_3.98.deb',
        ],
    );
});
