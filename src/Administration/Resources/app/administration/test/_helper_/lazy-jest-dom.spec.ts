/**
 * @sw-package framework
 */

import registerLazyJestDomMatchers from './lazy-jest-dom';

describe('test/_helper_/lazy-jest-dom', () => {
    /** @characterization */
    it('loads @testing-library/jest-dom matchers once and forwards context and arguments', () => {
        const registered: jest.ExpectExtendMap = {};
        const extend = jest.fn((matchers: jest.ExpectExtendMap) => {
            Object.assign(registered, matchers);
        });
        const realToBeVisible = jest.fn(function (this: jest.MatcherContext, received: unknown, extra: unknown) {
            return { pass: received === 'ok' && extra === 'extra', message: () => '' };
        });
        const realToHaveAttribute = jest.fn(function (this: jest.MatcherContext, received: unknown, attr: unknown) {
            return { pass: received === 'el' && attr === 'id', message: () => '' };
        });
        const loadMatchers = jest.fn(() => ({
            toBeVisible: realToBeVisible,
            toHaveAttribute: realToHaveAttribute,
        }));

        registerLazyJestDomMatchers(extend, loadMatchers);

        expect(loadMatchers).not.toHaveBeenCalled();
        expect(extend).toHaveBeenCalledTimes(1);

        const context = {} as jest.MatcherContext;
        const firstResult = registered.toBeVisible.call(context, 'ok', 'extra') as jest.CustomMatcherResult;

        expect(loadMatchers).toHaveBeenCalledTimes(1);
        expect(extend).toHaveBeenCalledTimes(1);
        expect(realToBeVisible).toHaveBeenCalledWith('ok', 'extra');
        expect(realToBeVisible.mock.contexts[0]).toBe(context);
        expect(firstResult.pass).toBe(true);

        const secondContext = {} as jest.MatcherContext;
        const secondResult = registered.toHaveAttribute.call(secondContext, 'el', 'id') as jest.CustomMatcherResult;

        expect(loadMatchers).toHaveBeenCalledTimes(1);
        expect(realToHaveAttribute).toHaveBeenCalledWith('el', 'id');
        expect(realToHaveAttribute.mock.contexts[0]).toBe(secondContext);
        expect(secondResult.pass).toBe(true);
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
    it('works end-to-end with global expect DOM matchers, .not, and asymmetric matchers', () => {
        const div = document.createElement('div');
        div.textContent = 'hello';
        document.body.appendChild(div);

        expect(div).toBeInTheDocument();
        expect(div).toBeVisible();
        expect(div).toHaveTextContent('hello');
        expect(div).not.toBeDisabled();
        const asymmetricVisible = (expect as unknown as { toBeVisible: () => unknown }).toBeVisible();
        expect({ el: div }).toEqual({ el: asymmetricVisible });

        div.remove();
        expect(div).not.toBeInTheDocument();
    });
});
