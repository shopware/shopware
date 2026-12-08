/**
 * @sw-package framework
 *
 * Discovery: read the installed bundles from var/plugins.json, group their
 * Administration source roots by extension (the nearest composer.json), and
 * resolve each root's nearest owned tsconfig/eslint config with its static
 * verdict (probe-static).
 */

import fs from 'fs';
import path from 'path';
import { SHIM_DIR_NAME, canonicalizePath, isWithin, readBundleConfig, relativePosix } from './shared';
import type { AdministrationTarget, BundleConfig, ExtensionToolingProject } from './shared';
import { eslintConfigVerdict, tsconfigVerdict } from './probe-static';

const ESLINT_CONFIG_NAMES = [
    'eslint.config.mjs',
    'eslint.config.js',
    'eslint.config.cjs',
    'eslint.config.ts',
];

/** The bundles of one extension root, with their source roots keyed by canonical path. */
interface ExtensionGroup {
    extensionRoot: string;
    technicalNames: Set<string>;
    targets: Map<string, { sourcePath: string; technicalNames: Set<string> }>;
}

export function discoverProjects(
    projectRoot: string,
    administrationRoot: string,
    bundleDumpPath: string,
): ExtensionToolingProject[] {
    return discoverProjectsFromBundles(projectRoot, administrationRoot, readBundleConfig(bundleDumpPath));
}

export function discoverProjectsFromBundles(
    projectRoot: string,
    administrationRoot: string,
    bundles: BundleConfig[],
): ExtensionToolingProject[] {
    const groups = groupBundlesByExtension(projectRoot, administrationRoot, bundles);
    const usedNames = new Map<string, number>();

    return [...groups.values()]
        .sort((left, right) => left.extensionRoot.localeCompare(right.extensionRoot))
        .map((group) => {
            // A second extension with the same folder name is prefixed with its parent folder.
            const baseName = path.basename(group.extensionRoot);
            const nameCount = usedNames.get(baseName) ?? 0;

            usedNames.set(baseName, nameCount + 1);

            return {
                name: nameCount === 0 ? baseName : `${path.basename(path.dirname(group.extensionRoot))}-${baseName}`,
                technicalNames: [...group.technicalNames].sort(),
                basePath: relativePosix(projectRoot, group.extensionRoot),
                vendor: isWithin(group.extensionRoot, path.join(projectRoot, 'vendor')),
                targets: [...group.targets.values()]
                    .sort((left, right) => left.sourcePath.localeCompare(right.sourcePath))
                    .map((target) => describeTarget(projectRoot, group.extensionRoot, target)),
            };
        });
}

function groupBundlesByExtension(
    projectRoot: string,
    administrationRoot: string,
    bundles: BundleConfig[],
): Map<string, ExtensionGroup> {
    const administrationSourcePath = path.resolve(administrationRoot, 'src');
    const groups = new Map<string, ExtensionGroup>();

    for (const bundle of bundles) {
        const administrationPath = bundle.administration?.path;

        if (!administrationPath) {
            continue;
        }

        const bundleBasePath = path.isAbsolute(bundle.basePath)
            ? path.normalize(bundle.basePath)
            : path.resolve(projectRoot, bundle.basePath);
        const sourcePath = path.resolve(bundleBasePath, administrationPath);

        // var/plugins.json is only semi-trusted (it mirrors installed plugin
        // composer data): an absolute or `../`-traversing basePath must not make
        // the tools read, check or print files outside the project. Both sides
        // are canonicalized so a symlinked project root (macOS /var →
        // /private/var) does not reject legitimate targets.
        if (
            !fs.existsSync(sourcePath) ||
            sourcePath === administrationSourcePath ||
            !isWithin(canonicalizePath(sourcePath), canonicalizePath(projectRoot))
        ) {
            continue;
        }

        const extensionRoot = findExtensionRoot(projectRoot, bundleBasePath);
        const group: ExtensionGroup = groups.get(extensionRoot) ?? {
            extensionRoot,
            technicalNames: new Set<string>(),
            targets: new Map(),
        };
        // Several bundles can point at one source root: the canonical path is the
        // dedupe key, while the stored path stays in the project-root namespace.
        const canonicalSourcePath = canonicalizePath(sourcePath);
        const target = group.targets.get(canonicalSourcePath) ?? {
            sourcePath: path.normalize(sourcePath),
            technicalNames: new Set<string>(),
        };

        group.technicalNames.add(bundle.technicalName);
        target.technicalNames.add(bundle.technicalName);
        group.targets.set(canonicalSourcePath, target);
        groups.set(extensionRoot, group);
    }

    return groups;
}

function describeTarget(
    projectRoot: string,
    extensionRoot: string,
    target: { sourcePath: string; technicalNames: Set<string> },
): AdministrationTarget {
    const tsconfig = findNearestConfig(target.sourcePath, extensionRoot, ['tsconfig.json']);
    const eslintConfig = findNearestConfig(target.sourcePath, extensionRoot, ESLINT_CONFIG_NAMES);
    // A bridge sits beside the config it serves: the source root's parent
    // (per-root bridge) or the directory of an owned config (shared bridge).
    const bridgeDirs = new Set([path.dirname(target.sourcePath)]);

    for (const config of [tsconfig, eslintConfig]) {
        if (config) {
            bridgeDirs.add(path.dirname(config));
        }
    }

    return {
        technicalNames: [...target.technicalNames].sort(),
        sourcePath: relativePosix(projectRoot, target.sourcePath),
        adminFolder: relativePosix(projectRoot, path.dirname(target.sourcePath)),
        bridgePresent: [...bridgeDirs].some((dir) => fs.existsSync(path.join(dir, SHIM_DIR_NAME, 'tsconfig.json'))),
        tsconfig: tsconfig ? tsconfigVerdict(tsconfig, relativePosix(projectRoot, tsconfig)) : null,
        eslintConfig: eslintConfig ? eslintConfigVerdict(eslintConfig, relativePosix(projectRoot, eslintConfig)) : null,
    };
}

/** The first of `fileNames` found walking up from `startPath`, never above `boundaryPath`. */
function findNearestConfig(startPath: string, boundaryPath: string, fileNames: string[]): string | null {
    let currentPath = startPath;

    while (isWithin(currentPath, boundaryPath)) {
        for (const fileName of fileNames) {
            const candidate = path.join(currentPath, fileName);

            if (fs.existsSync(candidate)) {
                return candidate;
            }
        }

        if (currentPath === boundaryPath) {
            break;
        }

        currentPath = path.dirname(currentPath);
    }

    return null;
}

/**
 * The nearest directory above a bundle with a composer.json — the extension
 * root, so a multi-bundle suite groups under its shared composer root. The
 * project root itself never counts (its composer.json is the shop's).
 */
function findExtensionRoot(projectRoot: string, bundleBasePath: string): string {
    let currentPath = bundleBasePath;

    while (isWithin(currentPath, projectRoot) && currentPath !== projectRoot) {
        if (fs.existsSync(path.join(currentPath, 'composer.json'))) {
            return currentPath;
        }

        currentPath = path.dirname(currentPath);
    }

    return bundleBasePath;
}
