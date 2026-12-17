/**
 * Keeps the system packages that `playwright install-deps` downloads through apt between runs of hosted runners.
 * Called by .github/actions/playwright-install: `key` before the cache restore, `restore` after it, `store` after the install.
 */

import { execFileSync } from "node:child_process";
import {
    appendFileSync,
    copyFileSync,
    mkdirSync,
    readFileSync,
    readdirSync,
    rmSync,
} from "node:fs";
import { join } from "node:path";

const APT_ARCHIVES = "/var/cache/apt/archives";

type Lockfile = { packages?: Record<string, { version?: string }> };
type CacheKeyParts = {
    version: string;
    image: string;
    "image-version": string;
};

export const cacheKeyParts = (
    lockfile: Lockfile,
    env: Record<string, string | undefined>,
): CacheKeyParts => {
    const version =
        lockfile.packages?.["node_modules/playwright-core"]?.version;
    if (!version) {
        throw new Error(
            "The lockfile has no node_modules/playwright-core package.",
        );
    }

    // Only the hosted runners set these two
    const { ImageOS: image, ImageVersion: imageVersion } = env;
    if (!image || !imageVersion) {
        throw new Error(
            "ImageOS and ImageVersion are not set, this is not a hosted runner.",
        );
    }

    return { version, image, "image-version": imageVersion };
};

export const packageFiles = (names: string[]): string[] =>
    names.filter((name) => name.endsWith(".deb")).sort();

// One line per package, as `dpkg-query -W -f '${Package}\t${Version}\t${Architecture}\n'` prints them
export const installedPackageFiles = (
    names: string[],
    dpkgOutput: string,
): string[] => {
    const installed = new Set(
        dpkgOutput
            .split("\n")
            .filter((line) => line !== "")
            .map((line) => {
                const [name, version, architecture] = line.split("\t");

                // apt writes the colon of an epoch as %3a in the file name
                return `${name}_${version.replaceAll(":", "%3a")}_${architecture}.deb`;
            }),
    );

    return packageFiles(names).filter((name) => installed.has(name));
};

const listPackages = (directory: string): string[] =>
    packageFiles(readdirSync(directory));

const writeKey = (lockfilePath: string): void => {
    const parts = cacheKeyParts(
        JSON.parse(readFileSync(lockfilePath, "utf8")) as Lockfile,
        process.env,
    );
    const output = process.env.GITHUB_OUTPUT;
    if (!output) {
        throw new Error("GITHUB_OUTPUT is not set.");
    }

    appendFileSync(
        output,
        Object.entries(parts)
            .map(([name, value]) => `${name}=${value}\n`)
            .join(""),
    );
};

const restore = (cacheDirectory: string): void => {
    mkdirSync(cacheDirectory, { recursive: true });
    const packages = listPackages(cacheDirectory);
    if (packages.length > 0) {
        // The archive directory of apt belongs to root
        execFileSync(
            "sudo",
            [
                "cp",
                "-t",
                APT_ARCHIVES,
                ...packages.map((name) => join(cacheDirectory, name)),
            ],
            {
                stdio: "inherit",
            },
        );
    }

    console.log(`Handed ${packages.length} restored packages to apt`);
};

const store = (cacheDirectory: string): void => {
    mkdirSync(cacheDirectory, { recursive: true });
    listPackages(cacheDirectory).forEach((name) =>
        rmSync(join(cacheDirectory, name)),
    );

    // Keep only the installed versions: a cache restored for an earlier image leaves its outdated files in the archive
    const dpkgOutput = execFileSync(
        "dpkg-query",
        ["-W", "-f", "${Package}\t${Version}\t${Architecture}\n"],
        {
            encoding: "utf8",
            maxBuffer: 64 * 1024 * 1024,
        },
    );
    const packages = installedPackageFiles(
        readdirSync(APT_ARCHIVES),
        dpkgOutput,
    );
    packages.forEach((name) =>
        copyFileSync(join(APT_ARCHIVES, name), join(cacheDirectory, name)),
    );

    console.log(`Kept ${packages.length} packages for the next run`);
};

if (import.meta.url === `file://${process.argv[1]}`) {
    const [command, argument] = process.argv.slice(2);
    const commands: Record<string, (argument: string) => void> = {
        key: writeKey,
        restore,
        store,
    };

    if (!command || !argument || !commands[command]) {
        process.stderr.write(
            "usage: playwright-apt-cache.ts key <package-lock.json> | restore <directory> | store <directory>\n",
        );
        process.exit(2);
    }

    commands[command](argument);
}
