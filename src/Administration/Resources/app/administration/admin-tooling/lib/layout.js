/**
 * @sw-package framework
 *
 * What this package assumes about shopware/shopware. The rest comes from the repository at the fetched commit:
 * the files and npm packages of the tooling from its list, the versions from the package.json and the lock
 * file of the Administration.
 */

/** Where the tooling comes from unless `SHOPWARE_ADMIN_TOOLING_REPOSITORY` names another git URL or folder. */
const DEFAULT_REPOSITORY = 'https://github.com/shopware/shopware.git';

/** The branch the tooling is taken from unless `--tooling-ref` or `SHOPWARE_ADMIN_TOOLING_REF` names another ref. */
const DEFAULT_REF = 'trunk';

/** The Administration app, relative to the repository root. */
const ADMINISTRATION_PATH = 'src/Administration/Resources/app/administration';

/** The list of the files and npm packages the upgrade tooling consists of, relative to the Administration. */
const TOOLING_LIST_PATH = 'extension-tooling/upgrade-tooling.json';

/** The npm script of the Administration that runs the codemods. */
const UPGRADE_SCRIPT = 'extension-tooling:upgrade';

module.exports = { DEFAULT_REPOSITORY, DEFAULT_REF, ADMINISTRATION_PATH, TOOLING_LIST_PATH, UPGRADE_SCRIPT };
