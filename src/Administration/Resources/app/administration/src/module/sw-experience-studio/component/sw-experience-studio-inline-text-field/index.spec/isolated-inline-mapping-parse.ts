/**
 * Gives every inline text field test an empty once-cache of the parse util, so it asks the mocked service again.
 * Use the forwarders as the `jest.mock` factory of the util and call `resetInlineMappingParses` in `beforeEach`.
 *
 * @sw-package discovery
 */
type ParseUtil = Record<string, (...args: unknown[]) => unknown>;

const PARSE_UTIL_PATH = '../../../util/inline-mapping-parse.util';

let freshParseUtil: ParseUtil | null = null;

/** @private */
export function resetInlineMappingParses(): void {
    jest.isolateModules(() => {
        freshParseUtil = jest.requireActual<ParseUtil>(PARSE_UTIL_PATH);
    });
}

function forwardTo(exportName: string) {
    return (...args: unknown[]): unknown => {
        if (freshParseUtil === null) {
            throw new Error('Call resetInlineMappingParses() in beforeEach before the field parses.');
        }

        return freshParseUtil[exportName](...args);
    };
}

/** @private */
export const isolatedInlineMappingParseUtil: ParseUtil = Object.fromEntries(
    Object.keys(jest.requireActual<ParseUtil>(PARSE_UTIL_PATH)).map((exportName) => [exportName, forwardTo(exportName)]),
);
