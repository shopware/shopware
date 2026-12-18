/**
 * @sw-package framework
 *
 * Discovery: read the installed extensions from var/plugins.json, group their
 * Administration source roots by extension, and resolve each root's nearest
 * owned tsconfig/eslint config plus its statically-derived TS/ESLint mode.
 * An extension named by path (`--extension`) is read from its folder instead.
 */

import fs from 'fs';
import path from 'path';
import { globSync } from 'glob';
import {
    SHIM_DIR_NAME,
    bundleAdministrationSource,
    canonicalizePath,
    findExtensionRoot,
    findNearestConfig,
    isWithin,
    readBundleConfig,
    relativePosix,
} from './shared';
import type { AdministrationTarget, BundleConfig, ExtensionToolingProject } from './shared';
import { eslintConfigVerdict, tsconfigVerdict } from './probe-static';

const ESLINT_CONFIG_NAMES = [
    'eslint.config.mjs',
    'eslint.config.js',
    'eslint.config.cjs',
    'eslint.config.ts',
];

export function discoverProjects(
    projectRoot: string,
    administrationRoot: string,
    bundleDumpPath: string,
): ExtensionToolingProject[] {
    return discoverProjectsFromBundles(projectRoot, administrationRoot, readBundleConfig(bundleDumpPath));
}

/** The plugin class name from the extension's composer.json, else the folder name. */
function extensionTechnicalName(extensionRoot: string): string {
    try {
        const composer = JSON.parse(fs.readFileSync(path.join(extensionRoot, 'composer.json'), 'utf8')) as {
            extra?: { 'shopware-plugin-class'?: unknown };
        };
        const pluginClass = composer.extra?.['shopware-plugin-class'];

        if (typeof pluginClass === 'string' && pluginClass !== '') {
            return pluginClass.split('\\').pop() ?? pluginClass;
        }
    } catch {
        // An app, or a folder without a readable composer.json.
    }

    return path.basename(extensionRoot);
}

/**
 * The bundles of an extension folder, found the way var/plugins.json would list them: one per Administration
 * source root in the folder itself (an app) or below its `src/` (a plugin, or a package of several bundles).
 * The bundle in the folder itself or in its `src/` is the plugin and carries the plugin class name, because a
 * CI checkout folder is rarely named like the plugin. Any other bundle is named after its own folder.
 *
 * @example
 * extensionBundles('/dev/swag-paypal');
 * // → [{ technicalName: 'SwagPayPal', basePath: '/dev/swag-paypal/src', administration: { path: 'Resources/app/administration/src' } }]
 */
export function extensionBundles(extensionRoot: string): BundleConfig[] {
    const root = path.resolve(extensionRoot);
    const pluginName = extensionTechnicalName(root);

    return globSync('{Resources,src/**/Resources}/app/administration/src/', {
        cwd: root,
        ignore: ['**/node_modules/**', '**/vendor/**'],
    })
        .sort()
        .map((sourcePath) => {
            const bundleRoot = path.resolve(root, sourcePath, '..', '..', '..', '..');
            const isPlugin = bundleRoot === root || bundleRoot === path.join(root, 'src');

            return {
                technicalName: isPlugin ? pluginName : path.basename(bundleRoot),
                basePath: bundleRoot,
                administration: { path: 'Resources/app/administration/src' },
            };
        });
}

export function discoverProjectsFromBundles(
    projectRoot: string,
    administrationRoot: string,
    bundles: BundleConfig[],
    /**
     * The folders named via `--extension`. Each bundle then belongs to the folder that holds it, and its sources
     * must lie inside that folder instead of inside the project root.
     */
    extensionRoots?: string[],
): ExtensionToolingProject[] {
    const administrationSourcePath = path.resolve(administrationRoot, 'src');
    const vendorRoot = path.join(projectRoot, 'vendor');
    const namedRootOf = (bundle: BundleConfig) => {
        if (extensionRoots === undefined) {
            return undefined;
        }

        const bundleBasePath = canonicalizePath(path.resolve(projectRoot, bundle.basePath));

        return extensionRoots.find((root) => isWithin(bundleBasePath, canonicalizePath(root)));
    };

    interface ProjectGroup {
        extensionRoot: string;
        technicalNames: Set<string>;
        targets: Map<string, { sourcePath: string; technicalNames: Set<string> }>;
    }

    const groups = new Map<string, ProjectGroup>();

    for (const bundle of bundles) {
        const namedRoot = namedRootOf(bundle);

        if (extensionRoots !== undefined && namedRoot === undefined) {
            continue;
        }

        const source = bundleAdministrationSource(projectRoot, bundle, namedRoot);

        if (source === null || source.sourcePath === administrationSourcePath) {
            continue;
        }

        const { bundleBasePath, sourcePath } = source;
        const extensionRoot = namedRoot ?? findExtensionRoot(projectRoot, bundleBasePath);
        const group = groups.get(extensionRoot) ?? {
            extensionRoot,
            technicalNames: new Set<string>(),
            targets: new Map<string, { sourcePath: string; technicalNames: Set<string> }>(),
        };

        group.technicalNames.add(bundle.technicalName);
        const canonicalSourcePath = canonicalizePath(sourcePath);
        const target = group.targets.get(canonicalSourcePath) ?? {
            // Keep paths in the caller's project-root namespace for portable
            // manifest entries; use the canonical form only as the dedupe key.
            sourcePath: path.normalize(sourcePath),
            technicalNames: new Set<string>(),
        };

        target.technicalNames.add(bundle.technicalName);
        group.targets.set(canonicalSourcePath, target);
        groups.set(extensionRoot, group);
    }

    const usedNames = new Map<string, number>();

    return [...groups.values()]
        .sort((left, right) => left.extensionRoot.localeCompare(right.extensionRoot))
        .map((group) => {
            const baseName = path.basename(group.extensionRoot);
            const nameCount = usedNames.get(baseName) ?? 0;

            usedNames.set(baseName, nameCount + 1);

            const name = nameCount === 0 ? baseName : `${path.basename(path.dirname(group.extensionRoot))}-${baseName}`;
            const targets: AdministrationTarget[] = [...group.targets.values()]
                .sort((left, right) => left.sourcePath.localeCompare(right.sourcePath))
                .map((target) => {
                    const tsconfig = findNearestConfig(target.sourcePath, group.extensionRoot, ['tsconfig.json']);
                    const eslintConfig = findNearestConfig(target.sourcePath, group.extensionRoot, ESLINT_CONFIG_NAMES);
                    // A bridge sits beside the config it serves: the source root
                    // itself (per-root bridge) or the directory of the owned config
                    // that extends it (root-config bridge). Check every candidate so
                    // a root-config bridge is not mistaken for "no bridge".
                    const bridgeDirs = new Set<string>([path.dirname(target.sourcePath)]);

                    if (tsconfig) {
                        bridgeDirs.add(path.dirname(tsconfig));
                    }

                    if (eslintConfig) {
                        bridgeDirs.add(path.dirname(eslintConfig));
                    }

                    return {
                        technicalNames: [...target.technicalNames].sort(),
                        sourcePath: relativePosix(projectRoot, target.sourcePath),
                        adminFolder: relativePosix(projectRoot, path.dirname(target.sourcePath)),
                        bridgePresent: [...bridgeDirs].some((dir) =>
                            fs.existsSync(path.join(dir, SHIM_DIR_NAME, 'tsconfig.json')),
                        ),
                        tsconfig: tsconfig ? tsconfigVerdict(tsconfig, relativePosix(projectRoot, tsconfig)) : null,
                        eslintConfig: eslintConfig
                            ? eslintConfigVerdict(eslintConfig, relativePosix(projectRoot, eslintConfig))
                            : null,
                    };
                });

            return {
                name,
                technicalNames: [...group.technicalNames].sort(),
                basePath: relativePosix(projectRoot, group.extensionRoot),
                vendor: isWithin(group.extensionRoot, vendorRoot),
                targets,
            };
        });
}
