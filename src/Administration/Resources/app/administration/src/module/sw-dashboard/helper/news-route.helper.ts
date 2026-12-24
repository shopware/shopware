/**
 * @sw-package after-sales
 */
import type { RouteLocationNamedRaw, RouteParams, Router } from 'vue-router';
import type AclService from 'src/app/service/acl.service';
import type { AppModuleDefinition } from 'src/core/service/api/app-modules.service';
import type { DashboardNewsAction } from 'src/core/service/api/dashboard-news.api.service';

/**
 * @private
 */
export type DashboardNewsLink =
    | { component: 'a'; attributes: { href: string; target: '_blank'; rel: 'noopener' }; isExternal: true }
    | { component: 'router-link'; attributes: { to: RouteLocationNamedRaw }; isExternal: false };

const APP_MODULE_ROUTE = 'sw.extension.module';

// Without the app or the source of its module, the page of an app shows an error or keeps loading
function hasAppModule(apps: AppModuleDefinition[], { appName, moduleName }: RouteParams): boolean {
    const app = apps.find(({ name }) => name === appName);
    const module = moduleName ? app?.modules.find(({ name }) => name === moduleName) : app?.mainModule;

    return !!module?.source;
}

/**
 * @private
 */
export function opensAppPage(action: DashboardNewsAction): boolean {
    return 'route' in action && action.route === APP_MODULE_ROUTE;
}

/**
 * @private
 */
export default function resolveNewsRoute(
    action: DashboardNewsAction,
    router: Router,
    acl: AclService,
    apps: AppModuleDefinition[],
): RouteLocationNamedRaw | null {
    if (!('route' in action)) {
        return null;
    }

    const route = { name: action.route, params: action.params };

    try {
        const { matched, meta, params } = router.resolve(route);

        if (opensAppPage(action) && !hasAppModule(apps, params)) {
            return null;
        }

        const redirect = matched.at(-1)?.redirect;
        const privileges = [
            meta.privilege,
            // The router does not follow a redirect here, but its guard checks the page behind it
            typeof redirect === 'object' && 'name' in redirect && router.resolve({ params, ...redirect }).meta.privilege,
            // The page of an app checks the privilege of its app itself
            opensAppPage(action) && `app.${String(params.appName)}`,
        ];

        return privileges.every((privilege) => typeof privilege !== 'string' || acl.can(privilege)) ? route : null;
    } catch {
        // The router throws for an unknown page and for a missing param
        return null;
    }
}

/**
 * @private
 */
export function resolveNewsLink(
    action: DashboardNewsAction,
    router: Router,
    acl: AclService,
    apps: AppModuleDefinition[],
): DashboardNewsLink | null {
    if ('url' in action) {
        return { component: 'a', attributes: { href: action.url, target: '_blank', rel: 'noopener' }, isExternal: true };
    }

    const route = resolveNewsRoute(action, router, acl, apps);

    return route ? { component: 'router-link', attributes: { to: route }, isExternal: false } : null;
}
