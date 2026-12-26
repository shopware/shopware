/**
 * @sw-package framework
 */

const { version } = require('../package.json');
const { ToolingFetchError, ToolingSetupError, UsageError } = require('./errors');
const { UPGRADE_HELP, runUpgrade } = require('./upgrade');

const HELP = `Shopware Administration tooling for the folder of an extension, without a Shopware project.

Usage:
  admin-tooling <command> [options]

Commands:
  upgrade <extension>   Apply the codemods that prepare Administration code for newer Shopware versions.

Options:
  -h, --help            Help, also per command: admin-tooling upgrade --help
  -v, --version         The version of this package.`;

const COMMAND_HELP = { upgrade: UPGRADE_HELP };

function fail(message) {
    const red = process.stderr.isTTY && !process.env.NO_COLOR;

    console.error(red ? `\u001b[31m${message}\u001b[39m` : message);
}

/**
 * @param {string[]} argv
 * @param {NodeJS.ProcessEnv} [env]
 * @returns {Promise<number>} The exit code.
 */
async function main(argv, env = process.env) {
    const [command, ...rest] = argv;

    if (command === undefined || command === '--help' || command === '-h' || command === 'help') {
        console.log(COMMAND_HELP[rest[0]] ?? HELP);

        return command === undefined ? 2 : 0;
    }

    if (command === '--version' || command === '-v') {
        console.log(version);

        return 0;
    }

    try {
        if (command === 'upgrade') {
            return await runUpgrade(rest, env);
        }

        throw new UsageError(`Unknown command "${command}".`);
    } catch (error) {
        if (error instanceof UsageError) {
            fail(error.message);
            console.error(`\n${COMMAND_HELP[command] ?? HELP}`);

            return 2;
        }

        if (error instanceof ToolingFetchError || error instanceof ToolingSetupError) {
            fail(error.message);

            return 1;
        }

        throw error;
    }
}

module.exports = { main };
