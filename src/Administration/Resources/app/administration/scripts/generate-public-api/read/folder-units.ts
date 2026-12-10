/**
 * @sw-package framework
 *
 * What the units of a folder share, whether it holds snippets or registers filters, directives or privileges:
 * they are public in both flag states, are named by the folder above them, have their report in place of the
 * folder, and no two folders of a kind get the same name.
 */
import { byCodePoint } from '../helpers/code-point-order';
import { BOTH_STATES } from '../model/flag-states';
import type { FolderUnit } from '../model/model';

/**
 * @private
 *
 * What one folder holds, as its reader finds it.
 */
export type FolderParts = Pick<FolderUnit, 'sources' | 'members' | 'notes' | 'sections'>;

/** `src/module/sw-order/snippet` is named `sw-order`, `src/app/filter` is named `app`. */
function folderUnitName(folder: string): string {
    return folder.split('/').at(-2) ?? folder;
}

/** The report of the folder below `public-api/`, at the path of the folder: `module/sw-order/acl`. */
function folderReportFile(folder: string): string {
    return folder.replace(/^src\//, '');
}

/** Two folders of one kind under the same name would share their element ids and their entry in the index. */
function assertUniqueFolderNames(word: string, units: FolderUnit[]): void {
    const folders = new Map<string, string>();

    units.forEach(({ name, folder }) => {
        const first = folders.get(name);

        if (first !== undefined) {
            throw new Error(`The ${word} folders ${first} and ${folder} would both be named ${name}.`);
        }

        folders.set(name, folder);
    });
}

/**
 * @private
 *
 * The units of the folders, sorted by name. `parts` reads what one folder holds.
 */
export function folderUnits<Value>(
    word: string,
    byFolder: Map<string, Value>,
    parts: (folder: string, value: Value) => FolderParts,
): FolderUnit[] {
    const units = [...byFolder]
        .map(
            ([folder, value]): FolderUnit => ({
                name: folderUnitName(folder),
                folder,
                file: folderReportFile(folder),
                visibility: 'public',
                states: BOTH_STATES,
                ...parts(folder, value),
            }),
        )
        .sort((a, b) => byCodePoint(a.name, b.name));

    assertUniqueFolderNames(word, units);

    return units;
}
