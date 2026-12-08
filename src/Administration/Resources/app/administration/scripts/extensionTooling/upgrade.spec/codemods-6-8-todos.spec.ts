/**
 * @sw-package framework
 *
 * Acceptance spec of the comment-only 6.8 codemods. A plugin with one realistic extension file per codemod is upgraded
 * once with `--write`. Like `codemods.spec.ts`, it checks per codemod the count and the spots it marks, each with a
 * codemod comment of its id. The rule specs pin the exact comments. A second run changes nothing and keeps listing
 * the spots as manual work.
 */

import fs from 'fs';
import path from 'path';
import type { ExtensionUpgrade } from '../upgrade';
import { cleanupTempProject } from '../test-helpers';
import type { UpgradeFixtureProject } from './fixtures';
import {
    PLUGIN,
    codemodReport,
    commitAll,
    createUpgradeProject,
    expectCodemodComment,
    manualSpots,
    upgradeFirstExtension,
    writeFiles,
} from './fixtures';
import { TODO_CODEMOD_CASES as CASES } from './codemods-6-8-todos.fixture';

jest.setTimeout(120_000);

const ADMINISTRATION = `${PLUGIN}/src/Resources/app/administration`;

const FILES = CASES.flatMap((upgradeCase) => Object.keys(upgradeCase.files));

/** The spots of a codemod as `<file below the administration folder>:<line>`. */
const spotsOf = (extension: ExtensionUpgrade, id: string) => manualSpots(extension, id, 'src/Resources/app/administration/');

describe('scripts/extensionTooling/upgrade 6.8 comment-only codemods', () => {
    let project: UpgradeFixtureProject;
    let firstRun: ExtensionUpgrade;

    const read = (file: string) => fs.readFileSync(path.join(project.projectRoot, ADMINISTRATION, file), 'utf8');

    beforeAll(async () => {
        project = createUpgradeProject('sw-tooling-upgrade-todos-');
        CASES.forEach(({ files }) => writeFiles(project.projectRoot, ADMINISTRATION, files));
        commitAll(path.join(project.projectRoot, PLUGIN));
        firstRun = await upgradeFirstExtension(project, { write: true });

        if (firstRun.errors.length > 0) {
            throw new Error(firstRun.errors.join('\n'));
        }
    });

    afterAll(() => {
        cleanupTempProject(project.projectRoot);
    });

    it.each(CASES)('$id: $behaviour', ({ id, spots }) => {
        expect(codemodReport(firstRun, id).changes).toBe(spots.length);
        expect(spotsOf(firstRun, id)).toEqual(spots);
        spots.forEach((spot) => expectCodemodComment(read, spot, id));
    });

    it('a second run changes no file, reports no changes and keeps the spots as manual work', async () => {
        commitAll(path.join(project.projectRoot, PLUGIN));

        const before = FILES.map(read);
        const secondRun = await upgradeFirstExtension(project, { write: true });

        expect(FILES.map(read)).toEqual(before);
        expect(Object.fromEntries(CASES.map(({ id }) => [id, codemodReport(secondRun, id).changes]))).toEqual(
            Object.fromEntries(CASES.map(({ id }) => [id, 0])),
        );
        expect(Object.fromEntries(CASES.map(({ id }) => [id, spotsOf(secondRun, id)]))).toEqual(
            Object.fromEntries(CASES.map(({ id, spots }) => [id, spots])),
        );
    });
});
