/**
 * @sw-package framework
 *
 * @module core/service/utils/types
 */

import {
    isArray,
    isBoolean,
    isDate,
    isEmpty,
    isEqual,
    isFunction,
    isNumber,
    isObject,
    isPlainObject,
    isRegExp,
    isString,
} from 'lodash-es';

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default {
    isObject,
    isPlainObject,
    isEmpty,
    isRegExp,
    isArray,
    isFunction,
    isDate,
    isString,
    isBoolean,
    isEqual,
    isNumber,
    isUndefined,
};

/**
 * Checks if a value is undefined
 */
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export function isUndefined(value: unknown): boolean {
    return typeof value === 'undefined';
}
