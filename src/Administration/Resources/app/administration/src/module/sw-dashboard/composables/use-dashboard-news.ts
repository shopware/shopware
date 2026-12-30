/**
 * @sw-package after-sales
 */
import truncate from 'lodash-es/truncate';
import { computed, onBeforeUnmount, ref } from 'vue';
import type { ComputedRef, Ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRouter } from 'vue-router';
import useSnackbar from 'src/app/composables/use-snackbar';
import type { AppModuleDefinition } from 'src/core/service/api/app-modules.service';
import type { DashboardNewsItem } from 'src/core/service/api/dashboard-news.api.service';
import { opensAppPage, resolveNewsLink } from '../helper/news-route.helper';
import type { DashboardNewsLink } from '../helper/news-route.helper';

const USER_CONFIG_KEY = 'core.dashboardNews';
const MAX_DISMISSED = 200;
const UNDO_DURATION = 10000;
const UNDO_TITLE_LENGTH = 38;

// Outlives the component, so the next one waits for the saves of the last one
let lastSave: Promise<void> = Promise.resolve();

async function loadApps(items: DashboardNewsItem[]): Promise<AppModuleDefinition[]> {
    const appsStore = Shopware.Store.get('shopwareApps');

    if (appsStore.appsLoaded || !items.some((item) => opensAppPage(item.action))) {
        return appsStore.apps;
    }

    // The admin menu has no apps yet, so ask for them
    try {
        const apps = await Shopware.Service('appModulesService').fetchAppModules();

        // The admin menu may have loaded them meanwhile, then its list stays
        if (!appsStore.appsLoaded) {
            appsStore.apps = apps;
            appsStore.appsLoaded = true;
        }
    } catch {
        // Without the apps, the items that open the page of an app stay hidden
    }

    return appsStore.appsLoaded ? appsStore.apps : [];
}

// Resolves null when the stored list cannot be loaded
async function loadDismissedIds(): Promise<string[] | null> {
    await lastSave;

    // Not from the cache: another tab, or a save that got no answer, may have changed the list.
    // search() logs a failed request and resolves undefined instead of rejecting
    const response = await Shopware.Service('userConfigService').search([USER_CONFIG_KEY], true);

    if (!response) {
        return null;
    }

    const stored = response.data?.[USER_CONFIG_KEY];

    return Array.isArray(stored) ? (stored as string[]) : [];
}

function saveDismissedIds(ids: string[]): void {
    const latestIds = ids.slice(-MAX_DISMISSED);

    // One save after the other, so a slow one cannot overwrite a newer list
    lastSave = lastSave
        .then(() => Shopware.Service('userConfigService').upsert({ [USER_CONFIG_KEY]: latestIds }))
        .catch(() => {
            // The component keeps its list until the news are loaded again
        });
}

function useUndoSnackbars(): { offerUndo: (item: DashboardNewsItem, onUndo: () => void) => void } {
    const i18n = useI18n();
    const snackbars = useSnackbar();
    const snackbarIds: string[] = [];

    function offerUndo({ title }: DashboardNewsItem, onUndo: () => void): void {
        const { id } = snackbars.addSnackbar({
            message: i18n.t('sw-dashboard.news.dismissMessage', {
                title: truncate(title, { length: UNDO_TITLE_LENGTH, separator: ' ', omission: '…' }),
            }),
            link: { text: i18n.t('sw-dashboard.news.undo'), onClick: onUndo },
            duration: UNDO_DURATION,
        });

        snackbarIds.push(id);
    }

    // Undo works on the component, so its snackbars leave with it
    onBeforeUnmount(() => snackbarIds.forEach((id) => snackbars.removeSnackbar(id)));

    return { offerUndo };
}

/**
 * Loads the news the user can open and remembers the ones the user dismisses. Each component has its own state.
 *
 * @private
 */
export default function useDashboardNews(): {
    isLoading: Ref<boolean>;
    links: ComputedRef<Map<string, DashboardNewsLink>>;
    visibleItems: ComputedRef<DashboardNewsItem[]>;
    loadNews: () => Promise<void>;
    dismissItem: (id: string, onUndo: () => void) => void;
} {
    const router = useRouter();
    const { offerUndo } = useUndoSnackbars();

    const isLoading = ref(false);
    const items = ref<DashboardNewsItem[]>([]);
    const apps = ref<AppModuleDefinition[]>([]);
    const dismissedIds = ref<string[]>([]);
    let canSaveDismissedIds = false;

    // Resolved once with the apps known at load time, so apps loaded later cannot move the items
    const links = computed(() => {
        const newsLinks = new Map<string, DashboardNewsLink>();

        items.value.forEach((item) => {
            const link = resolveNewsLink(item.action, router, Shopware.Service('acl'), apps.value);

            if (link) {
                newsLinks.set(item.id, link);
            }
        });

        return newsLinks;
    });

    // An item whose Admin page is missing or not allowed makes room for the next one
    const visibleItems = computed(() =>
        items.value.filter((item) => !dismissedIds.value.includes(item.id) && links.value.has(item.id)),
    );

    async function loadNews(): Promise<void> {
        isLoading.value = true;

        try {
            const [response, storedIds] = await Promise.all([
                Shopware.Service('dashboardNewsService').getNews(),
                loadDismissedIds(),
            ]);

            apps.value = await loadApps(response.items);
            dismissedIds.value = storedIds ?? [];
            // Without the stored list, a save would overwrite it
            canSaveDismissedIds = storedIds !== null;
            items.value = response.items;
        } catch {
            // Without items there is nothing to show
        } finally {
            isLoading.value = false;
        }
    }

    function changeDismissedIds(ids: string[]): void {
        const feedIds = items.value.map((item) => item.id);

        dismissedIds.value = [...new Set(ids)].filter((id) => feedIds.includes(id));

        if (canSaveDismissedIds) {
            saveDismissedIds(dismissedIds.value);
        }
    }

    function restoreItem(id: string): void {
        changeDismissedIds(dismissedIds.value.filter((dismissedId) => dismissedId !== id));
    }

    function dismissItem(id: string, onUndo: () => void): void {
        const item = items.value.find((candidate) => candidate.id === id);

        if (!item) {
            return;
        }

        changeDismissedIds([...dismissedIds.value, id]);
        offerUndo(item, () => {
            restoreItem(id);
            onUndo();
        });
    }

    return { isLoading, links, visibleItems, loadNews, dismissItem };
}
