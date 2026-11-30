/**
 * @sw-package framework
 */
import { AxiosError } from 'axios';
import { createI18n } from 'vue-i18n';
import createApiErrorMessage from './api-error-message.helper';

const FALLBACK = 'An unexpected error occurred.';

function createResponseError(status: number, data: unknown): AxiosError {
    return Object.assign(new AxiosError(`Request failed with status code ${status}`), { response: { status, data } });
}

describe('core/helper/api-error-message.helper', () => {
    beforeEach(() => {
        const i18n = createI18n({
            legacy: false,
            locale: 'en-GB',
            missingWarn: false,
            messages: {
                'en-GB': {
                    global: {
                        'error-codes': {
                            CONTENT__DUPLICATE_PRODUCT_NUMBER: 'Product No. "{number}" is already assigned.',
                        },
                    },
                },
            },
        });

        jest.spyOn(Shopware, 'Snippet', 'get').mockReturnValue({ t: i18n.global.t } as unknown as typeof Shopware.Snippet);
    });

    it('returns the snippet of the error code filled with the error parameters', () => {
        const error = createResponseError(400, {
            errors: [
                {
                    code: 'CONTENT__DUPLICATE_PRODUCT_NUMBER',
                    detail: 'Product with number "SW10000.1" already exists.',
                    meta: { parameters: { number: 'SW10000.1' } },
                },
            ],
        });

        expect(createApiErrorMessage(error, FALLBACK)).toBe('Product No. "SW10000.1" is already assigned.');
    });

    it.each([
        {
            name: 'a request that timed out',
            error: new AxiosError('timeout of 30000ms exceeded', AxiosError.ECONNABORTED),
        },
        {
            name: 'a response without API errors',
            error: createResponseError(502, '<html>Bad Gateway</html>'),
        },
        {
            name: 'an error code without a snippet',
            error: createResponseError(400, {
                errors: [
                    {
                        code: 'd94b19cc-114f-4f44-9cc4-4138e80a87b9',
                        detail: 'This value is too long. It should have 64 characters or less.',
                        meta: { parameters: { '{{ limit }}': '64' } },
                    },
                ],
            }),
        },
        {
            name: 'a reference to deleted data',
            error: createResponseError(400, {
                errors: [
                    {
                        code: 'FRAMEWORK__INVALID_FOREIGN_KEY_REFERENCE',
                        detail: 'The field "optionId" on "product_option" references a missing "property_group_option" entity or version. Original error: SQLSTATE[23000]: Integrity constraint violation: 1452',
                    },
                ],
            }),
        },
        {
            name: 'a server error',
            error: createResponseError(500, {
                errors: [{ code: '1062', detail: 'SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry' }],
            }),
        },
    ])('returns the fallback for $name', ({ error }) => {
        expect(createApiErrorMessage(error, FALLBACK)).toBe(FALLBACK);
    });
});
