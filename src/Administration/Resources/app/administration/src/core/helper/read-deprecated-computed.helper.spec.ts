/**
 * @sw-package framework
 */
import readDeprecatedComputed from './read-deprecated-computed.helper';

describe('src/core/helper/read-deprecated-computed.helper', () => {
    afterEach(() => {
        jest.restoreAllMocks();
    });

    it('runs a computed function with the component as this', () => {
        const vm = {
            label: 'Deprecated label',
            $options: {
                computed: {
                    title(this: { label: string }) {
                        return this.label;
                    },
                },
            },
        };

        expect(readDeprecatedComputed('V6_8_0_0', vm, 'title')).toBe('Deprecated label');
    });

    it('runs the getter of a computed with a getter and a setter', () => {
        const vm = {
            label: 'Deprecated label',
            $options: {
                computed: {
                    title: {
                        get(this: { label: string }) {
                            return this.label;
                        },
                    },
                },
            },
        };

        expect(readDeprecatedComputed('V6_8_0_0', vm, 'title')).toBe('Deprecated label');
    });

    it('runs the getter with the deprecations of the given major silenced', () => {
        const silence = jest
            .spyOn(Shopware.Feature, 'silence')
            .mockImplementation((_majorFlag, callback) => `silenced ${String(callback())}`);
        const vm = {
            $options: {
                computed: {
                    title: () => 'Deprecated label',
                },
            },
        };

        expect(readDeprecatedComputed('V6_9_0_0', vm, 'title')).toBe('silenced Deprecated label');
        expect(silence).toHaveBeenCalledWith('V6_9_0_0', expect.any(Function));
    });
});
