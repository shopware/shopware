/**
 * Checks that the behaviour specs under specs/ and the tests that verify them agree.
 * See coding-guidelines/core/spec-driven-development.md.
 *
 * Usage: composer spec:check [-- --verbose | --format=json]
 */
import { check } from '../core/check.ts';
import { defaultOptions, projectDirFrom } from '../core/config.ts';
import { formatReference, uncoveredExamples } from '../core/model.ts';

const args = process.argv.slice(2);
const verbose = args.includes('--verbose') || args.includes('-v');
const json = args.includes('--format=json');

const report = check(defaultOptions(projectDirFrom(import.meta.dirname)));

if (json) {
    process.stdout.write(`${JSON.stringify(report, null, 2)}\n`);
} else {
    for (const spec of report.specs) {
        const uncovered = uncoveredExamples(report, spec);
        const total = spec.examples.length;

        console.log(
            `${spec.domain}/${spec.area}  ${spec.id}  ${spec.title} (${spec.status}): ` +
                `${total - uncovered.length}/${total} examples verified`,
        );

        if (!verbose) {
            continue;
        }

        for (const example of spec.examples) {
            const locations = report.references[example.id] ?? [];
            console.log(`  ${locations.length === 0 ? '✗' : '✓'} ${example.id}`);

            for (const location of locations) {
                console.log(`      ${formatReference(location)}`);
            }
        }
    }

    for (const warning of report.warnings) {
        console.error(`WARNING ${warning.message}`);
    }

    for (const error of report.errors) {
        console.error(`ERROR   ${error}`);
    }
}

process.exitCode = report.errors.length > 0 ? 1 : 0;
