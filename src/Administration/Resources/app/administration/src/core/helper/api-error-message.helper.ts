/**
 * @sw-package framework
 */

type ApiErrorResponse = {
    response?: {
        data?: {
            errors?: ShopwareHttpError[];
        };
    };
};

type Translate = (key: string, parameters: object) => string;

/**
 * @private
 */
export default function createApiErrorMessage(error: unknown, fallback: string): string {
    const apiError = (error as ApiErrorResponse | undefined)?.response?.data?.errors?.[0];

    if (!apiError) {
        return fallback;
    }

    const snippetKey = `global.error-codes.${apiError.code}`;
    const translate = Shopware.Snippet?.t as Translate | undefined;
    const message = translate?.(snippetKey, apiError.meta?.parameters ?? {}) ?? snippetKey;

    return message !== snippetKey ? message : fallback;
}
