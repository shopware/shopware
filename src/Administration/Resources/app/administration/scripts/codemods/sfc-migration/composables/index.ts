/**
 * @sw-package framework
 * @private
 */

/**
 * The mixin conversion table: one descriptor per mixin that has a composable (see types.ts for the shape).
 * A descriptor's members flow through the same `ctx.bindings` rewrite as the component's own members.
 * A mixin without a descriptor keeps the whole component on the Options API: a half-converted `mixins` array
 * has no safe meaning.
 */

import path from 'node:path';
import { readRegistry } from '../../../../build/vite-plugins/virtual-shopware-modules/index';
import {
    type ComposableCallback,
    type ComposableDescriptor,
    type ComposableProvidedProp,
    type ComposableScaffold,
} from './types';
import { COMPOSABLE_DESCRIPTORS } from './descriptors';

/** The composables `shopware:composables` publishes to extensions, read from the checked-in registry. */
const PUBLISHED_COMPOSABLES: ReadonlySet<string> = new Set(
    readRegistry(path.resolve(__dirname, '../../../..'))['shopware:composables'].exports,
);

/** The descriptor covering a mixin registered under `name`, if one exists. */
function findComposableDescriptor(name: string): ComposableDescriptor | undefined {
    return COMPOSABLE_DESCRIPTORS.find((descriptor) => descriptor.mixinNames.includes(name));
}

/** Every member a composable takes from its host, including a scaffold's `iocMember`. */
function composableCallbacks(descriptor: ComposableDescriptor): ComposableCallback[] {
    const iocMember = descriptor.scaffold?.iocMember;

    return [...(descriptor.callbackArgs ?? []), ...(iocMember ? [{ name: iocMember, kind: 'callback' as const }] : [])];
}

/**
 * A scaffold that drives a member of its host owns a lifecycle that keeps calling it, so its composable is
 * called even when the component reads nothing from it.
 */
function scaffoldRunsUnread(descriptor: ComposableDescriptor): boolean {
    return descriptor.scaffold?.iocMember !== undefined;
}

export {
    type ComposableCallback,
    type ComposableDescriptor,
    type ComposableProvidedProp,
    type ComposableScaffold,
    COMPOSABLE_DESCRIPTORS,
    PUBLISHED_COMPOSABLES,
    composableCallbacks,
    findComposableDescriptor,
    scaffoldRunsUnread,
};
