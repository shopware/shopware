#!/usr/bin/env node
import { runNpmAudit } from '../run-npm-audit.ts';

/**
 * Run from the project directory: node ./scripts/runNpmAudit.ts
 *
 * Prefer an "overrides" entry in package.json over ignoring an advisory.
 * Each ignored advisory needs a comment explaining why it is safe to ignore.
 */
runNpmAudit({
    ignoredGHSAs: [
        // @actions/glob globEscape ReDoS, moderate, no patched release.
        // @shopware-ag/gh-project-automation only imports its types, so the code is never loaded.
        // Remove this once gh-project-automation drops the dependency or a patched release exists.
        'https://github.com/advisories/GHSA-2gwh-2hvc-7qgh',
    ],
});
