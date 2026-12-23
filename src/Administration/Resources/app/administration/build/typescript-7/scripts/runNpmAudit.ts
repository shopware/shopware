#!/usr/bin/env node
import { runNpmAudit } from '../../../../../../../../.github/bin/js/run-npm-audit.ts';

/** Run from the toolchain directory: node ./scripts/runNpmAudit.ts */
runNpmAudit({
    ignoredGHSAs: [],
});
