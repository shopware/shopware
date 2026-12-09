/**
 * @sw-package framework
 *
 * Prints the `.api.md` report of every snippet folder, with the keys and their signatures, and the entries of
 * the folders in `index.json`.
 */
import type { Model, SnippetUnit } from '../model/model';
import { memberSections } from './print-members';
import { line, notesSection, printOutline, printReportFile } from './report-outline';

function printReport(unit: SnippetUnit, model: Model): string {
    return printReportFile(`Snippet keys of ${unit.folder}`, `the snippet keys of \`${unit.folder}\``, [
        printOutline(
            [
                line(`snippets ${unit.name}`),
                ...unit.sources.map((source) => line(`  source ${source}`)),
            ],
            [...memberSections(unit.members, ['snippet'], model.flags), notesSection(unit.notes)],
            false,
        ),
    ]);
}

/**
 * @private
 *
 * The report of every snippet folder by its snapshot file.
 */
export function printSnippetReports(model: Model): [string, string][] {
    return model.snippets.map((unit) => [unit.file, printReport(unit, model)]);
}

/**
 * @private
 *
 * The snippet folders in `index.json`, by name, with their report and the files their keys come from. The
 * `snippets` entry of the index maps every key to these names.
 */
export function snippetIndexEntries({ snippets }: Model): { snippetFiles: Record<string, object> } {
    return {
        snippetFiles: Object.fromEntries(snippets.map(({ name, file, sources }) => [name, { file, sources }])),
    };
}
