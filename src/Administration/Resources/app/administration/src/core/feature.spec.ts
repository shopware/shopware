/**
 * @sw-package framework
 */

import Feature, { deprecationBaselineKey, UNREGISTERED_UPCOMING_MAJORS } from 'src/core/feature';
import deprecationBaseline from 'src/core/deprecation-baseline.json';
import { useProductionDeprecationGuard } from 'test/_helper_/deprecations';
import { flagsOf, loadFeatureConfig, normalizeFeatureFlag } from '../../scripts/feature-flags';

const listedBaselineKeys: string[] = [];

/**
 * Lists `key` in the deprecation baseline that `Feature.triggerDeprecationOrThrow` reads, until the test ends.
 * Use it for runtime cases; the Jest baseline helper only changes the Jest-side copy.
 *
 * @example
 * listInDeprecationBaseline('oldMethod() is deprecated.');
 */
function listInDeprecationBaseline(key: string): void {
    (deprecationBaseline as Record<string, unknown>)[key] = { 'sw-page': ['default', 'major'] };
    listedBaselineKeys.push(key);
}

describe('src/core/feature', () => {
    const originalFlags = { ...Feature.flags };

    beforeEach(() => {
        useProductionDeprecationGuard();
        Feature.init({ V7_0_0_0: false });
    });

    afterEach(() => {
        listedBaselineKeys.splice(0).forEach((key) => {
            delete (deprecationBaseline as Record<string, unknown>)[key];
        });
        Feature.flags = { ...originalFlags };
        jest.restoreAllMocks();
    });

    describe('triggerDeprecationOrThrow', () => {
        it('throws once the major flag is active for a message the deprecation baseline does not list', () => {
            Feature.init({ V7_0_0_0: true });
            listInDeprecationBaseline('otherMethod() is deprecated.');

            expect(() => Feature.triggerDeprecationOrThrow('V7_0_0_0', 'oldMethod() is deprecated.')).toThrow(
                'Tried to access deprecated functionality: oldMethod() is deprecated.',
            );
        });

        it('logs an error instead of throwing for a message in the deprecation baseline', () => {
            const error = jest.spyOn(console, 'error').mockImplementation(() => {});
            Feature.init({ V7_0_0_0: true });
            listInDeprecationBaseline('baselinedMethod() is deprecated.');

            const message = 'baselinedMethod() is deprecated.\nUsed in: sw-page > sw-example';

            expect(() => Feature.triggerDeprecationOrThrow('V7_0_0_0', message)).not.toThrow();
            expect(error).toHaveBeenCalledWith(
                '[Deprecation]',
                `${message}\nThis deprecation is in the core deprecation baseline, so it does not throw yet. Migrate your usage before the major: it will throw then.`,
            );
        });

        it('warns for a message in the deprecation baseline while the major flag is inactive', () => {
            const warn = jest.spyOn(console, 'warn').mockImplementation(() => {});
            const error = jest.spyOn(console, 'error').mockImplementation(() => {});
            listInDeprecationBaseline('inactiveBaselinedMethod() is deprecated.');

            Feature.triggerDeprecationOrThrow('V7_0_0_0', 'inactiveBaselinedMethod() is deprecated.');

            expect(error).not.toHaveBeenCalled();
            expect(warn).toHaveBeenCalledWith('[Deprecation]', 'inactiveBaselinedMethod() is deprecated.');
        });

        it('logs an error instead of the warning for a flag that is not registered', () => {
            const warn = jest.spyOn(console, 'warn').mockImplementation(() => {});
            const error = jest.spyOn(console, 'error').mockImplementation(() => {});

            Feature.triggerDeprecationOrThrow('V6_8_0', 'typoMethod() is deprecated.');

            expect(warn).not.toHaveBeenCalled();
            expect(error).toHaveBeenCalledWith(
                '[Deprecation]',
                'typoMethod() is deprecated.\nNote: this deprecation has a typo: "V6_8_0" is an unknown feature flag. Please fix it.',
            );
        });

        it('warns instead of the error for an upcoming major the backend does not register yet', () => {
            const warn = jest.spyOn(console, 'warn').mockImplementation(() => {});
            const error = jest.spyOn(console, 'error').mockImplementation(() => {});

            Feature.triggerDeprecationOrThrow('V6_9_0_0', 'upcomingMethod() is deprecated.');

            expect(error).not.toHaveBeenCalled();
            expect(warn).toHaveBeenCalledWith('[Deprecation]', 'upcomingMethod() is deprecated.');
        });

        it('lists only upcoming majors the backend does not register yet', () => {
            const registeredFlags = flagsOf(loadFeatureConfig()).map(({ name }) => normalizeFeatureFlag(name));

            expect(registeredFlags).toContain('V6_8_0_0');
            expect(UNREGISTERED_UPCOMING_MAJORS.filter((flag) => registeredFlags.includes(flag))).toEqual([]);
        });

        it('warns once per message while the major flag is inactive', () => {
            const warn = jest.spyOn(console, 'warn').mockImplementation(() => {});

            Feature.triggerDeprecationOrThrow('V7_0_0_0', 'otherMethod() is deprecated.');
            Feature.triggerDeprecationOrThrow('V7_0_0_0', 'otherMethod() is deprecated.');

            expect(warn).toHaveBeenCalledTimes(1);
            expect(warn).toHaveBeenCalledWith('[Deprecation]', 'otherMethod() is deprecated.');
        });

        it('warns for each distinct message while the major flag is inactive', () => {
            const warn = jest.spyOn(console, 'warn').mockImplementation(() => {});

            Feature.triggerDeprecationOrThrow('V7_0_0_0', 'firstMethod() is deprecated.');
            Feature.triggerDeprecationOrThrow('V7_0_0_0', 'secondMethod() is deprecated.');

            expect(warn.mock.calls).toEqual([
                ['[Deprecation]', 'firstMethod() is deprecated.'],
                ['[Deprecation]', 'secondMethod() is deprecated.'],
            ]);
        });

        it('warns once per message, whoever it blames', () => {
            const warn = jest.spyOn(console, 'warn').mockImplementation(() => {});

            Feature.triggerDeprecationOrThrow('V7_0_0_0', 'blamedMethod() is deprecated.', { _blame: 'author' });
            Feature.triggerDeprecationOrThrow('V7_0_0_0', 'blamedMethod() is deprecated.');

            expect(warn.mock.calls).toEqual([['[Deprecation]', 'blamedMethod() is deprecated.']]);
        });

        it('throws once the major flag is active, whoever it blames', () => {
            Feature.init({ V7_0_0_0: true });

            expect(() =>
                Feature.triggerDeprecationOrThrow('V7_0_0_0', 'blamedMethod() is deprecated.', { _blame: 'author' }),
            ).toThrow('Tried to access deprecated functionality: blamedMethod() is deprecated.');
        });
    });

    describe('silence', () => {
        it('runs the callback and returns its result', () => {
            expect(Feature.silence('V7_0_0_0', () => 'legacy')).toBe('legacy');
        });

        it('silences the deprecations of its major inside the callback', () => {
            const warn = jest.spyOn(console, 'warn').mockImplementation(() => {});

            Feature.silence('v7.0.0.0', () =>
                Feature.triggerDeprecationOrThrow('V7_0_0_0', 'silencedMethod() is deprecated.'),
            );
            Feature.triggerDeprecationOrThrow('V7_0_0_0', 'silencedMethod() is deprecated.');

            expect(warn.mock.calls).toEqual([['[Deprecation]', 'silencedMethod() is deprecated.']]);
        });

        it('keeps the deprecations of other majors inside the callback', () => {
            const warn = jest.spyOn(console, 'warn').mockImplementation(() => {});

            Feature.silence('V7_0_0_0', () =>
                Feature.triggerDeprecationOrThrow('V6_9_0_0', 'otherMajorMethod() is deprecated.'),
            );

            expect(warn).toHaveBeenCalledWith('[Deprecation]', 'otherMajorMethod() is deprecated.');
        });

        it('silences nothing once the major flag is active', () => {
            Feature.init({ V7_0_0_0: true });

            expect(() =>
                Feature.silence('V7_0_0_0', () =>
                    Feature.triggerDeprecationOrThrow('V7_0_0_0', 'majorMethod() is deprecated.'),
                ),
            ).toThrow('Tried to access deprecated functionality: majorMethod() is deprecated.');
        });

        it('silences nothing once the major flag is active, in the dotted spelling too', () => {
            Feature.init({ V7_0_0_0: true });

            expect(() =>
                Feature.silence('v7.0.0.0', () =>
                    Feature.triggerDeprecationOrThrow('V7_0_0_0', 'dottedMajorMethod() is deprecated.'),
                ),
            ).toThrow('Tried to access deprecated functionality: dottedMajorMethod() is deprecated.');
        });

        it('stays silenced until the outermost of nested calls returns', () => {
            const warn = jest.spyOn(console, 'warn').mockImplementation(() => {});

            Feature.silence('V7_0_0_0', () => {
                Feature.silence('V7_0_0_0', () => undefined);
                Feature.triggerDeprecationOrThrow('V7_0_0_0', 'nestedMethod() is deprecated.');
            });

            expect(warn).not.toHaveBeenCalled();
            expect(Feature.isSilenced('V7_0_0_0')).toBe(false);
        });

        it('ends the silencing when the callback throws', () => {
            expect(() =>
                Feature.silence('V7_0_0_0', () => {
                    throw new Error('legacy path failed');
                }),
            ).toThrow('legacy path failed');
            expect(Feature.isSilenced('V7_0_0_0')).toBe(false);
        });

        it('returns the promise of an async callback and silences only what runs before its first await', async () => {
            const warn = jest.spyOn(console, 'warn').mockImplementation(() => {});

            const loading = Feature.silence('V7_0_0_0', async () => {
                Feature.triggerDeprecationOrThrow('V7_0_0_0', 'asyncMethodGuard() is deprecated.');
                await Promise.resolve();
                Feature.triggerDeprecationOrThrow('V7_0_0_0', 'afterAwaitMethod() is deprecated.');

                return 'legacy';
            });

            expect(Feature.isSilenced('V7_0_0_0')).toBe(false);
            await expect(loading).resolves.toBe('legacy');
            expect(warn.mock.calls).toEqual([['[Deprecation]', 'afterAwaitMethod() is deprecated.']]);
        });

        it('passes on the rejection of an async callback, with the silencing already over', async () => {
            const loading = Feature.silence('V7_0_0_0', async () => {
                await Promise.resolve();

                throw new Error('legacy path failed');
            });

            expect(Feature.isSilenced('V7_0_0_0')).toBe(false);
            await expect(loading).rejects.toThrow('legacy path failed');
        });

        it('silences nothing and logs an error for an unknown flag', () => {
            const error = jest.spyOn(console, 'error').mockImplementation(() => {});
            const warn = jest.spyOn(console, 'warn').mockImplementation(() => {});

            expect(
                Feature.silence('V7_0_0', () => {
                    Feature.triggerDeprecationOrThrow('V7_0_0_0', 'typoSilencedMethod() is deprecated.');

                    return 'legacy';
                }),
            ).toBe('legacy');

            expect(error).toHaveBeenCalledWith(
                '[Feature]',
                'Feature.silence(\'V7_0_0\') silences nothing: "V7_0_0" is an unknown feature flag. Please fix it.',
            );
            expect(warn).toHaveBeenCalledWith('[Deprecation]', 'typoSilencedMethod() is deprecated.');
        });
    });

    describe('setSilenceCheck', () => {
        afterEach(() => {
            Feature.setSilenceCheck('feature-spec', () => false);
        });

        it('silences what the check silences, with the flag spelled as silenceKey() spells it', () => {
            const warn = jest.spyOn(console, 'warn').mockImplementation(() => {});
            const check = jest.fn((majorFlag: string) => majorFlag === 'V7_0_0_0');
            Feature.setSilenceCheck('feature-spec', check);

            Feature.triggerDeprecationOrThrow('v7.0.0.0', 'checkedMethod() is deprecated.');

            expect(check).toHaveBeenCalledWith('V7_0_0_0');
            expect(warn).not.toHaveBeenCalled();
        });

        it('replaces the check of the same name', () => {
            jest.spyOn(console, 'warn').mockImplementation(() => {});
            const replaced = jest.fn(() => true);
            const current = jest.fn(() => false);
            Feature.setSilenceCheck('feature-spec', replaced);
            Feature.setSilenceCheck('feature-spec', current);

            Feature.triggerDeprecationOrThrow('V7_0_0_0', 'replacedCheckMethod() is deprecated.');

            expect(replaced).not.toHaveBeenCalled();
            expect(current).toHaveBeenCalled();
        });

        it('asks the checks only about a deprecation it has not reported yet', () => {
            jest.spyOn(console, 'warn').mockImplementation(() => {});
            const check = jest.fn(() => false);
            Feature.setSilenceCheck('feature-spec', check);

            Feature.triggerDeprecationOrThrow('V7_0_0_0', 'repeatedMethod() is deprecated.');
            Feature.triggerDeprecationOrThrow('V7_0_0_0', 'repeatedMethod() is deprecated.');

            expect(check).toHaveBeenCalledTimes(1);
        });
    });

    describe('deprecationBaselineKey', () => {
        it('drops the component path the deprecation plugin appends', () => {
            expect(deprecationBaselineKey('The component "sw-x" is deprecated.\nUsed in: sw-page > sw-x')).toBe(
                'The component "sw-x" is deprecated.',
            );
        });
    });
});
