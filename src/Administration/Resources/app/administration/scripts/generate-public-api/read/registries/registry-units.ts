/**
 * @sw-package framework
 *
 * Builds the units of the registries that core fills: one per folder that registers filters, directives or ACL
 * privileges, with what its files register. Plugin code uses these names without the folder, so the break check
 * looks for a name in all folders.
 */
import { byCodePoint } from '../../helpers/code-point-order';
import { groupBy } from '../../helpers/group-by';
import type { FlagContext } from '../../model/flag-states';
import type { FolderUnit, RegistryKind } from '../../model/model';
import type { SourceTree } from '../../source/source-tree';
import type { Declarations } from '../declarations';
import { folderUnits } from '../folder-units';
import type { FolderParts } from '../folder-units';
import { readDirectives, readFilters } from './named-registrations';
import { readPrivileges } from './privileges';
import type { RegisteredMembers } from './registered-members';

const READERS: Record<
    RegistryKind,
    { word: string; read: (tree: SourceTree, declarations: Declarations, flags: FlagContext) => RegisteredMembers[] }
> = {
    filters: { word: 'filter', read: readFilters },
    directives: { word: 'directive', read: readDirectives },
    acl: { word: 'ACL', read: readPrivileges },
};

/**
 * A finding about a removed member points to the first registration of the file. In a folder with several files
 * that could be another file than the one that held it, so such a folder has no line for it.
 */
function registryParts(files: RegisteredMembers[]): FolderParts {
    const sorted = [...files].sort((a, b) => byCodePoint(a.file, b.file));

    return {
        sources: sorted.map(({ file }) => file),
        members: sorted.flatMap(({ members }) => members),
        notes: sorted.flatMap(({ notes }) => notes),
        sections: sorted.length === 1 ? sorted[0].sections : {},
    };
}

function unitsOf(kind: RegistryKind, tree: SourceTree, declarations: Declarations, flags: FlagContext): FolderUnit[] {
    const { word, read } = READERS[kind];
    const byFolder = groupBy(read(tree, declarations, flags), ({ file }) => file.slice(0, file.lastIndexOf('/')));

    return folderUnits(word, byFolder, (_folder, files) => registryParts(files));
}

/**
 * @private
 *
 * The folders of every registry, sorted by name.
 */
export function registryUnits(
    tree: SourceTree,
    declarations: Declarations,
    flags: FlagContext,
): Record<RegistryKind, FolderUnit[]> {
    return {
        filters: unitsOf('filters', tree, declarations, flags),
        directives: unitsOf('directives', tree, declarations, flags),
        acl: unitsOf('acl', tree, declarations, flags),
    };
}
