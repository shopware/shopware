/**
 * @sw-package framework
 */

/** The invocation itself is wrong, nothing was run. Exit code 2. */
class UsageError extends Error {}

/** The tooling could not be downloaded: no network, no git, or a ref that does not exist. Exit code 1. */
class ToolingFetchError extends Error {}

/** The downloaded tooling could not be made to run. Exit code 1. */
class ToolingSetupError extends Error {}

module.exports = { UsageError, ToolingFetchError, ToolingSetupError };
