/**
 * @sw-package framework
 */
import fs from 'node:fs';

/**
 * @private
 *
 * `SHOPWARE_FALLBACK_VERSION` of the `Kernel.php` at `kernelFile`, like `6.7.9999999-dev`, which `AnnotationTagTest`
 * compares the PHP annotations with. The Composer package has the file in `core/`, not `Core/`, so outside the
 * monorepo there can be no live version, and `valid-api-markers` then checks the format only.
 */
export function readLiveVersion(kernelFile: string): string | undefined {
    if (!fs.existsSync(kernelFile)) {
        return undefined;
    }

    const version = /SHOPWARE_FALLBACK_VERSION = '(?<version>[^']+)'/.exec(fs.readFileSync(kernelFile, 'utf8'))?.groups
        ?.version;

    if (version === undefined) {
        throw new Error(`${kernelFile} no longer defines SHOPWARE_FALLBACK_VERSION, which valid-api-markers needs.`);
    }

    return version;
}
