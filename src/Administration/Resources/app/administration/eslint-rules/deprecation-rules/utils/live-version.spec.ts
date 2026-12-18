/**
 * @sw-package framework
 */
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { readLiveVersion } from './live-version';

/**
 * The ESLint config reads the live version for `valid-api-markers`, and also loads where `Kernel.php` is missing.
 * @behavior
 * @see adr/2026-11-10-administration-public-api-snapshot.md
 */
describe('readLiveVersion', () => {
    let folder: string;

    beforeEach(() => {
        folder = fs.mkdtempSync(path.join(os.tmpdir(), 'live-version-'));
    });

    afterEach(() => {
        fs.rmSync(folder, { recursive: true, force: true });
    });

    function kernel(content: string): string {
        const file = path.join(folder, 'Kernel.php');
        fs.writeFileSync(file, content);

        return file;
    }

    /** @behavior */
    it('reads the fallback version of the kernel', () => {
        const file = kernel("final public const SHOPWARE_FALLBACK_VERSION = '6.7.9999999-dev';");

        expect(readLiveVersion(file)).toBe('6.7.9999999-dev');
    });

    /** @behavior */
    it('has no live version without a kernel, as in the Composer package', () => {
        expect(readLiveVersion(path.join(folder, 'Kernel.php'))).toBeUndefined();
    });

    /** @behavior */
    it('fails on a kernel without a fallback version', () => {
        const file = kernel('final class Kernel {}');

        expect(() => readLiveVersion(file)).toThrow(
            `${file} no longer defines SHOPWARE_FALLBACK_VERSION, which valid-api-markers needs.`,
        );
    });
});
