/**
 * @sw-package framework
 */

import registerLazyJestDomMatchers from './lazy-jest-dom';

describe('test/_helper_/lazy-jest-dom', () => {
    /** @characterization */
    it('loads @testing-library/jest-dom matchers only when a matcher is first invoked', () => {
        const registered: jest.ExpectExtendMap = {};
        const extend = jest.fn((matchers: jest.ExpectExtendMap) => {
            Object.assign(registered, matchers);
        });
        const realToBeVisible = jest.fn(function (this: jest.MatcherContext, received: unknown) {
            return { pass: received === 'ok', message: () => '' };
        });
        const loadMatchers = jest.fn(() => ({
            toBeVisible: realToBeVisible,
        }));

        registerLazyJestDomMatchers(extend, loadMatchers);

        expect(loadMatchers).not.toHaveBeenCalled();
        expect(extend).toHaveBeenCalledTimes(1);

        const context = {} as jest.MatcherContext;
        const firstResult = registered.toBeVisible.call(context, 'ok') as jest.CustomMatcherResult;

        expect(loadMatchers).toHaveBeenCalledTimes(1);
        expect(extend).toHaveBeenCalledTimes(2);
        expect(realToBeVisible).toHaveBeenCalledWith('ok');
        expect(firstResult.pass).toBe(true);

        // Subsequent calls hit the real matcher installed by the second extend() call.
        expect(registered.toBeVisible).toBe(realToBeVisible);
    });

    /** @characterization */
    it('covers every matcher exported by @testing-library/jest-dom/matchers', () => {
        const registeredNames: string[] = [];
        registerLazyJestDomMatchers((matchers) => {
            registeredNames.push(...Object.keys(matchers));
        });

        // eslint-disable-next-line @typescript-eslint/no-require-imports -- inspect the real jest-dom matcher list at test time
        const actualNames = Object.keys(require('@testing-library/jest-dom/matchers') as Record<string, unknown>).sort();

        expect(registeredNames.sort()).toEqual(actualNames);
    });

    /** @characterization */
    it('works end-to-end with global expect DOM matchers', () => {
        const div = document.createElement('div');
        div.textContent = 'hello';
        document.body.appendChild(div);

        expect(div).toBeInTheDocument();
        expect(div).toBeVisible();
        expect(div).toHaveTextContent('hello');

        div.remove();
    });
});
