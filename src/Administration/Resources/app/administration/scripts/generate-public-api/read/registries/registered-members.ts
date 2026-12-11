/**
 * @sw-package framework
 *
 * What a reader of a registry hands back: the members each source file registers, with the notes about what it
 * could not read there.
 */
import type ts from 'typescript';
import type { DeclaredKind, Member, UnitMembers } from '../../model/members';
import { groupBy } from '../../helpers/group-by';
import { Reading } from '../member-reading';
import type { Registered } from '../registered-units';

/**
 * @private
 *
 * The members one source file registers into a registry. `sections` holds the line a finding about a removed
 * member of the file points to.
 */
export interface RegisteredMembers extends Pick<UnitMembers, 'members' | 'notes' | 'sections'> {
    file: string;
}

/**
 * @private
 *
 * The members of every registration, by the file that registers them. `member` reads the members of one
 * registration, and notes in `reading` what it cannot read. `sections` holds the first registration of the
 * file for the `kind`.
 */
export function membersByFile<Registration extends Registered & { source: ts.SourceFile }>(
    kind: DeclaredKind,
    registrations: Registration[],
    member: (registration: Registration, reading: Reading) => Member[],
): RegisteredMembers[] {
    return [...groupBy(registrations, ({ registeredIn }) => registeredIn)].map(([file, ofFile]) => {
        const reading = new Reading(ofFile[0].source);

        return {
            file,
            members: ofFile.flatMap((registration) => member(registration, reading)),
            notes: reading.notes,
            sections: { [kind]: ofFile[0].at },
        };
    });
}
