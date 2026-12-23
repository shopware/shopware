/// <reference types="vite/types/importMeta.d.ts" />

/* eslint-disable @typescript-eslint/no-explicit-any */
/**
 * @sw-package framework
 */

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default ((): any[] => {
    const context = import.meta.glob('./**/!(*.spec).{j,t}s', {
        eager: true,
        import: 'default',
    });

    return Object.values(context);
})();
