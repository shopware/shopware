/**
 * @sw-package framework
 *
 * Types of `sw-block` for templates of single-file components.
 *
 * They are written by hand, because the component requires `sw-internal-component-name`. The Shopware setup transform
 * adds that prop at build time, so no source file contains it and the type check would report every `sw-block`.
 */
import type { DefineComponent } from 'vue';

declare module 'vue' {
    interface GlobalComponents {
        'sw-block': DefineComponent<{ name?: string; extends?: string; data?: object | null }>;
    }
}
