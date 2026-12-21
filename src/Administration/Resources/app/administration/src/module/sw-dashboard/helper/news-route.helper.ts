/**
 * @sw-package after-sales
 */
import type { RouteLocationNamedRaw, Router } from 'vue-router';
import type AclService from 'src/app/service/acl.service';
import type { DashboardNewsAction } from 'src/core/service/api/dashboard-news.api.service';

/**
 * @private
 */
export default function resolveNewsRoute(
    action: DashboardNewsAction,
    router: Router,
    acl: AclService,
): RouteLocationNamedRaw | null {
    if (!('route' in action)) {
        return null;
    }

    const route = { name: action.route, params: action.params };

    try {
        const { matched, meta, params } = router.resolve(route);
        const redirect = matched.at(-1)?.redirect;
        const privileges = [
            meta.privilege,
            // The router does not follow a redirect here, but its guard checks the page behind it
            typeof redirect === 'object' && 'name' in redirect && router.resolve({ params, ...redirect }).meta.privilege,
            // The page of an app checks the privilege of its app itself
            action.route === 'sw.extension.module' && `app.${String(params.appName)}`,
        ];

        return privileges.every((privilege) => typeof privilege !== 'string' || acl.can(privilege)) ? route : null;
    } catch {
        // The router throws for an unknown page and for a missing param
        return null;
    }
}
