/**
 * @sw-package framework
 */

/**
 * @private
 */
export type SystemCheckView = {
    // the component that shows the check's result; it gets the check as its `check` prop
    component?: string;
    // the page that fixes a failing check, offered as the action of its resolution
    resolveRoute?: string;
};

/**
 * How the Administration shows each check. A check without an entry gets the default view.
 * Extensions register their checks the same way:
 *
 *     Shopware.Service('systemCheckRegistry').register('MyCheck', { component: 'my-check-result' });
 *
 * @private
 */
export default class SystemCheckRegistry {
    private readonly views = new Map<string, SystemCheckView>();

    register(checkName: string, view: SystemCheckView): void {
        this.views.set(checkName, { ...this.views.get(checkName), ...view });
    }

    get(checkName: string): SystemCheckView {
        return this.views.get(checkName) ?? {};
    }
}
