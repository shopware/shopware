/**
 * @sw-package framework
 *
 * Where the pipeline stores pointers and reports. The page asks the Worker for `api/<path>`, and the Worker reads
 * `<path>.json` from the bucket. `.github/bin/public-api-report.bash` writes the same keys.
 */

/** @private */
export function pointerPath(pullRequest: number | string): string {
    return `pulls/${pullRequest}`;
}

/** @private */
export function reportPath(base: string, head: string): string {
    return `reports/${base}..${head}`;
}
