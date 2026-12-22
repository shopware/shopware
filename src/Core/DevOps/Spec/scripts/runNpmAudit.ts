#!/usr/bin/env node
import { runNpmAudit } from '../../../../../.github/bin/js/run-npm-audit.ts';

/**
 * Run from the project directory: node ./scripts/runNpmAudit.ts
 *
 * Prefer an update or an "overrides" entry in package.json over an entry here.
 * Each entry says why it is safe to ignore.
 */
runNpmAudit({
    ignoredGHSAs: [
        'https://github.com/advisories/GHSA-mrhx-c7xc-m3w5', // zod oversized collection DoS, high; transitive via @shopware-ag/meteor-admin-sdk of the Meteor component library. The spec reader is a local development tool that never calls the SDK and validates no untrusted input, and no patched zod 3 release exists.
    ],
});
