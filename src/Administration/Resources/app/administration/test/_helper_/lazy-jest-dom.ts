/**
 * @sw-package framework
 * @private
 */

const JEST_DOM_MATCHER_NAMES = [
    'toBeChecked',
    'toBeDisabled',
    'toBeEmpty',
    'toBeEmptyDOMElement',
    'toBeEnabled',
    'toBeInTheDOM',
    'toBeInTheDocument',
    'toBeInvalid',
    'toBePartiallyChecked',
    'toBeRequired',
    'toBeValid',
    'toBeVisible',
    'toContainElement',
    'toContainHTML',
    'toHaveAccessibleDescription',
    'toHaveAccessibleErrorMessage',
    'toHaveAccessibleName',
    'toHaveAttribute',
    'toHaveClass',
    'toHaveDescription',
    'toHaveDisplayValue',
    'toHaveErrorMessage',
    'toHaveFocus',
    'toHaveFormValues',
    'toHaveStyle',
    'toHaveTextContent',
    'toHaveValue',
] as const;

type JestDomMatchers = Record<string, jest.CustomMatcher>;

/**
 * Registers `@testing-library/jest-dom` matchers lazily so specs that do not call a DOM matcher
 * skip loading `aria-query` and all matcher modules on startup.
 *
 * @private
 */
export default function registerLazyJestDomMatchers(
    extend: (matchers: jest.ExpectExtendMap) => void = (matchers) => {
        expect.extend(matchers);
    },
    loadMatchers: () => JestDomMatchers = () =>
        // eslint-disable-next-line @typescript-eslint/no-require-imports -- load jest-dom matchers lazily on first invocation
        require('@testing-library/jest-dom/matchers') as JestDomMatchers,
): void {
    let loaded: JestDomMatchers | null = null;

    extend(
        Object.fromEntries(
            JEST_DOM_MATCHER_NAMES.map((name) => [
                name,
                function lazyJestDomMatcher(this: jest.MatcherContext, ...args: unknown[]) {
                    if (loaded === null) {
                        loaded = loadMatchers();
                        extend(loaded);
                    }

                    return loaded[name].apply(this, args as [unknown, ...unknown[]]);
                },
            ]),
        ),
    );
}
