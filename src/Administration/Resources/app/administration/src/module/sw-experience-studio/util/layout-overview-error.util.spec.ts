/**
 * @sw-package discovery
 */
import { LAYOUT_OVERVIEW_ERROR, getLayoutOverviewErrorCode } from './layout-overview-error.util';

describe('module/sw-experience-studio/util/layout-overview-error.util', () => {
    /** @characterization */
    it('reads the code of the first error of a failed request', () => {
        const error = {
            response: {
                data: {
                    errors: [
                        { code: LAYOUT_OVERVIEW_ERROR.layoutNameNotUnique },
                        { code: LAYOUT_OVERVIEW_ERROR.missingPrivilege },
                    ],
                },
            },
        };

        expect(getLayoutOverviewErrorCode(error)).toBe('CONTENT_SYSTEM__LAYOUT_NAME_NOT_UNIQUE');
    });

    /** @characterization */
    it.each([
        ['a failure without a response', new Error('Network Error')],
        ['a response without errors', { response: { data: {} } }],
        ['an error without a code', { response: { data: { errors: [{}] } } }],
        ['no error at all', null],
    ])('has no code for %s', (_case, error) => {
        expect(getLayoutOverviewErrorCode(error)).toBeNull();
    });
});
