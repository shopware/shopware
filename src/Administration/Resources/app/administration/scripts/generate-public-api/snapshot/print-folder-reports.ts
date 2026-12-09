/**
 * @sw-package framework
 *
 * Prints the `.api.md` report of every folder unit, with the snippet keys, filters, directives or privileges it
 * holds, and the entries of the folders in `index.json`.
 */
import { FOLDER_KIND_NAMES, FOLDER_KINDS } from '../model/model';
import type { FolderKind, FolderUnit, Model } from '../model/model';
import { memberSections } from './print-members';
import { line, notesSection, printOutline, printReportFile } from './report-outline';

function capitalized(text: string): string {
    return `${text.charAt(0).toUpperCase()}${text.slice(1)}`;
}

function printReport(kind: FolderKind, unit: FolderUnit, model: Model): string {
    const { title, member } = FOLDER_KINDS[kind];

    return printReportFile(`${capitalized(title)} of ${unit.folder}`, `the ${title} of \`${unit.folder}\``, [
        printOutline(
            [line(`${kind} ${unit.name}`), ...unit.sources.map((source) => line(`  source ${source}`))],
            [...memberSections(unit.members, [member], model.flags), notesSection(unit.notes)],
            false,
        ),
    ]);
}

/**
 * @private
 *
 * The report of every folder unit by its snapshot file.
 */
export function printFolderReports(model: Model): [string, string][] {
    return FOLDER_KIND_NAMES.flatMap((kind) =>
        model.folders[kind].map((unit): [string, string] => [unit.file, printReport(kind, unit, model)]),
    );
}

/**
 * @private
 *
 * The folder units in `index.json` by name, with their report and the files their members come from. The index
 * maps every snippet key, filter, directive and privilege to these names.
 */
export function folderIndexEntries({ folders }: Model): Record<string, Record<string, object>> {
    return Object.fromEntries(
        FOLDER_KIND_NAMES.map((kind) => [
            FOLDER_KINDS[kind].indexKey,
            Object.fromEntries(folders[kind].map(({ name, file, sources }) => [name, { file, sources }])),
        ]),
    );
}

/**
 * @private
 *
 * Every folder unit of the model.
 */
export function allFolderUnits({ folders }: Model): FolderUnit[] {
    return FOLDER_KIND_NAMES.flatMap((kind) => folders[kind]);
}
