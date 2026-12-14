/*
 * Events between the dev server plugin and the reader in the browser.
 * This module is imported on both sides, so it must not import anything from Node.js.
 */

/** Sent when a file under `specs/` is added, changed or removed */
export const SPECS_CHANGED_EVENT = 'specs:changed';

export interface SpecsChangedEvent {
    /** Path of the changed file, relative to the project directory */
    file: string;
}
