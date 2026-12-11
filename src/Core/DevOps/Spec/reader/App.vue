<script setup lang="ts">
import {
    MtBadge,
    MtBanner,
    MtButton,
    MtIcon,
    MtLoader,
    MtNav,
    MtSearch,
    MtStatusDot,
    MtThemeProvider,
    type NavSection,
    type Theme,
    useTheme,
} from '@shopware-ag/meteor-component-library';
import { computed, ref, watch } from 'vue';
import { domainHref, specHref } from './lib/links.ts';
import HashLink from './components/HashLink.vue';
import { coverage, displayName, gapCount, specsIn } from './lib/report.ts';
import DomainPage from './pages/DomainPage.vue';
import GapsPage from './pages/GapsPage.vue';
import OverviewPage from './pages/OverviewPage.vue';
import SpecPage from './pages/SpecPage.vue';
import { load, preference, remember, showToast, state } from './state.ts';

const report = computed(() => state.payload?.report ?? null);
const gaps = computed(() => (report.value ? gapCount(report.value) : 0));
const rescanning = ref(false);
const scale = ref(Number(preference('scale') ?? '100'));
const { theme, setTheme } = useTheme({ storageKey: 'spec-reader:theme' });
const THEMES: Theme[] = ['system', 'light', 'dark'];
const THEME_ICONS: Record<Theme, string> = { system: 'regular-desktop', light: 'regular-sun', dark: 'regular-moon' };

function nextTheme(): void {
    setTheme(THEMES[(THEMES.indexOf(theme.value) + 1) % THEMES.length]);
}

watch(
    scale,
    (value) => {
        document.documentElement.style.fontSize = `${value}%`;
        remember('scale', String(value));
    },
    { immediate: true },
);

/** Domains become sections, areas rows and specs nested rows of the Meteor navigation */
const navSections = computed<NavSection[]>(() => {
    if (report.value === null) {
        return [];
    }

    const current = report.value;
    const query = state.filter.trim().toLowerCase();
    const route = state.route;

    return current.domains.flatMap((domain) => {
        const areas = Object.keys(domain.areas).flatMap((area) => {
            const specs = specsIn(current, domain.name, area).filter(
                (spec) => query === '' || spec.title.toLowerCase().includes(query) || spec.id.toLowerCase().includes(query),
            );

            if (query !== '' && specs.length === 0) {
                return [];
            }

            return [
                {
                    id: `${domain.name}/${area}`,
                    label: displayName(area),
                    icon: 'regular-folder',
                    children: specs.map((spec) => ({
                        id: spec.id,
                        label: spec.title,
                        to: specHref(spec.id),
                        active: route.view === 'spec' && route.id === spec.id,
                    })),
                },
            ];
        });

        if (query !== '' && areas.length === 0) {
            return [];
        }

        return [
            {
                header: domain.title,
                items: [
                    {
                        id: `domain:${domain.name}`,
                        label: 'Domain overview',
                        icon: 'regular-books',
                        to: domainHref(domain.name),
                        active: route.view === 'domain' && route.name === domain.name,
                    },
                    ...areas,
                ],
            },
        ];
    });
});

const ratios = computed(() => {
    const result: Record<string, string> = {};
    for (const spec of report.value?.specs ?? []) {
        const { verified, total } = coverage(report.value!, spec);
        result[spec.id] = `${verified}/${total}`;
    }

    return result;
});

async function rescan(): Promise<void> {
    rescanning.value = true;

    try {
        if (await load(true)) {
            showToast('Tests rescanned');
        }
    } finally {
        rescanning.value = false;
    }
}
</script>

<template>
    <mt-theme-provider>
        <div class="reader">
            <header class="topbar">
                <a class="brand" href="#/">
                    <mt-icon name="regular-file-text" size="18px" decorative />
                    Shopware Specs
                </a>
                <mt-search v-model="state.filter" class="topbar__search" size="small" placeholder="Filter specs" />
                <nav class="topnav" aria-label="Pages">
                    <a href="#/" :aria-current="state.route.view === 'overview' ? 'page' : undefined"> Overview </a>
                    <a href="#/gaps" :aria-current="state.route.view === 'gaps' ? 'page' : undefined">
                        Gaps
                        <mt-badge v-if="gaps > 0" variant="attention" size="s">
                            {{ gaps }}
                        </mt-badge>
                    </a>
                </nav>
                <div class="topbar__tools">
                    <span class="live" title="The page updates when a file under specs/ changes">
                        <mt-status-dot variant="positive" size="s" pulse label="Live updates are on" />
                        live
                    </span>
                    <mt-button
                        size="small"
                        variant="secondary"
                        :is-loading="rescanning"
                        title="Tests are not watched; rescan them after adding a spec reference"
                        @click="rescan"
                    >
                        Rescan tests
                    </mt-button>
                    <mt-button
                        size="small"
                        variant="secondary"
                        title="Smaller text"
                        aria-label="Smaller text"
                        @click="scale = Math.max(80, scale - 10)"
                    >
                        A−
                    </mt-button>
                    <mt-button
                        size="small"
                        variant="secondary"
                        title="Larger text"
                        aria-label="Larger text"
                        @click="scale = Math.min(160, scale + 10)"
                    >
                        A+
                    </mt-button>
                    <mt-button
                        size="small"
                        variant="secondary"
                        square
                        :title="`Theme: ${theme}`"
                        :aria-label="`Theme: ${theme}, switch theme`"
                        @click="nextTheme"
                    >
                        <mt-icon :name="THEME_ICONS[theme]" size="14px" decorative />
                    </mt-button>
                </div>
            </header>

            <div class="layout">
                <aside class="sidebar">
                    <mt-nav :sections="navSections" :link-component="HashLink" label="Specs">
                        <template #suffix="{ item }">
                            <span v-if="item.id && ratios[item.id]" class="nav-ratio">
                                {{ ratios[item.id] }}
                            </span>
                        </template>
                    </mt-nav>
                </aside>

                <main class="content">
                    <mt-banner v-if="state.error !== null" variant="critical" title="The specs could not be loaded">
                        <pre>{{ state.error }}</pre>
                    </mt-banner>
                    <mt-loader v-else-if="report === null" />
                    <overview-page v-else-if="state.route.view === 'overview'" :report="report" />
                    <gaps-page v-else-if="state.route.view === 'gaps'" :report="report" />
                    <domain-page
                        v-else-if="state.route.view === 'domain'"
                        :report="report"
                        :name="state.route.name"
                        :source-url-template="state.payload!.sourceUrlTemplate"
                    />
                    <spec-page
                        v-else
                        :report="report"
                        :id="state.route.id"
                        :target="state.route.target"
                        :source-url-template="state.payload!.sourceUrlTemplate"
                        :revision="state.revision"
                    />
                </main>
            </div>

            <div v-if="state.toast" class="toast" role="status">
                {{ state.toast }}
            </div>
        </div>
    </mt-theme-provider>
</template>
