#!/usr/bin/env node
import { runNpmAudit } from '../../../.github/bin/js/run-npm-audit.ts';

/**
 * Run from the project directory: node ./scripts/runNpmAudit.ts
 *
 * When a new vulnerability is reported, prefer fixing it over ignoring:
 *
 * 1. First, try adding an "overrides" entry in package.json to pin the
 *    vulnerable transitive dependency to a fixed version.
 * 2. Only add a GHSA here if the vulnerability has no fix available, is a
 *    false positive, or only affects devDependencies and poses no real risk.
 *
 * Each entry should include a comment explaining why it is safe to ignore.
 *
 * Example:
 *   'https://github.com/advisories/GHSA-xxxx-xxxx-xxxx', // pkg-name issue, severity, devDep only, no fix available
 *
 * Current package.json pins address these advisories in the acceptance suite
 * dependency tree:
 * - GHSA-8988-4f7v-96qf by pinning lighthouse to 12.6.1
 * - GHSA-hmw2-7cc7-3qxx by pinning form-data to 4.0.6
 * - GHSA-h67p-54hq-rp68, GHSA-5p4m-2wfm-xmqj and GHSA-2883-xcg3-v3hh by pinning js-yaml to 4.3.2
 * - GHSA-2wm5-q62r-hmrv by pinning colord to 2.9.4
 * - GHSA-28wg-ghj8-5hjv and GHSA-2v37-7h3g-55p8 by pinning nanoid to 3.3.18
 * - GHSA-7c78-jf6q-g5cm by pinning tmp to 0.2.7
 * - GHSA-ghv9-86vm-4v8m by pinning cross-spawn to 7.1.2
 * - GHSA-cf2h-pxjq-68xw, GHSA-c859-jr93-m5j4 and GHSA-hqmv-qgp3-jx75 by pinning minimatch to 11.0.10
 * - GHSA-37g9-w4hg-h9qr by pinning ws to 8.23.1
 * - GHSA-c6wh-w8c3-cv3g by pinning glob to 14.0.7
 * - GHSA-rfgr-cjwv-66j6 by pinning semver to 5.7.3, 6.3.2 and 7.8.6
 */
runNpmAudit({
    ignoredGHSAs: [
        'https://github.com/advisories/GHSA-mrhx-c7xc-m3w5', // zod oversized collection DoS, test-only (chromium-bidi via Lighthouse/Puppeteer); browser automation uses developer-controlled inputs, no patched zod 3 release exists, and upgrading Lighthouse requires dropping Node 20 support
        'https://github.com/advisories/GHSA-jmr9-qjv8-65gv', // extract-zip symlink traversal via Lighthouse/Puppeteer browser downloads, test-only; fixed Lighthouse requires Node 22.19+ while this package still supports Node 20
        'https://github.com/advisories/GHSA-7pqw-9j4j-h8q3', // extract-zip arbitrary file writes via symlink archive entries, test-only; no fix in extract-zip itself and the fixed Lighthouse requires Node 22.19+ while this package still supports Node 20
    ],
});
