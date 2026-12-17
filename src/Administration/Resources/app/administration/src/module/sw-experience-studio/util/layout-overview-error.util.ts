/**
 * The error codes of the server that the Overview tells the merchant about, and how it reads the code of a failed
 * request.
 *
 * @sw-package discovery
 */

/** @private */
export const LAYOUT_OVERVIEW_ERROR = {
    layoutNotFound: 'CONTENT_SYSTEM__CONTENT_LAYOUT_NOT_FOUND',
    layoutIsDefault: 'CONTENT_SYSTEM__LAYOUT_IS_DEFAULT',
    layoutLandingPagesChanged: 'CONTENT_SYSTEM__LAYOUT_LANDING_PAGES_CHANGED',
    layoutNameNotUnique: 'CONTENT_SYSTEM__LAYOUT_NAME_NOT_UNIQUE',
    labelNotFound: 'CONTENT_SYSTEM__LAYOUT_LABEL_NOT_FOUND',
    labelNameNotUnique: 'CONTENT_SYSTEM__LAYOUT_LABEL_NAME_NOT_UNIQUE',
    savedViewLimitReached: 'CONTENT_SYSTEM__LAYOUT_OVERVIEW_VIEW_LIMIT_REACHED',
    missingPrivilege: 'FRAMEWORK__MISSING_PRIVILEGE_ERROR',
} as const;

/**
 * The code of the first error of a failed request, or `null` when the failure carries none.
 *
 * @private
 */
export function getLayoutOverviewErrorCode(error: unknown): string | null {
    const response = (error as { response?: { data?: { errors?: { code?: string }[] } } } | null)?.response;

    return response?.data?.errors?.[0]?.code ?? null;
}
