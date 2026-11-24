import template from './sw-settings-system-health-index.html.twig';
import './sw-settings-system-health-index.scss';
import { isOutdated, needsAttention, type SystemHealthCheck } from '../../types';
import tagLabel from '../../tag-label';

// SystemChecker runs categories in this order; a failing SYSTEM check skips the rest
const CATEGORY_ORDER = [
    'SYSTEM',
    'FEATURE',
    'EXTERNAL',
    'AUXILIARY',
];
const GROUPS = ['attention', 'passed', 'not-run'];
const POLL_INTERVAL_MS = 2000;
const ALL = '';

/**
 * Lists the system checks with their last result. Running checks happens in the background: the page asks the
 * API for the results again until every check it started has a new result. The tag filter is in the route query
 * (?tag=apps), so a filtered view can be linked.
 *
 * @sw-package framework
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: ['systemHealthApiService'],

    data(): {
        checks: SystemHealthCheck[];
        isLoading: boolean;
        // the checks that were started, with the time of their result before the run
        running: Record<string, string | null>;
        openCheck: string | null;
        openGroups: string[];
        pollTimeout: ReturnType<typeof setTimeout> | null;
    } {
        return {
            checks: [],
            isLoading: false,
            running: {},
            // one check open at a time; opening another closes it
            openCheck: null,
            openGroups: ['attention'],
            pollTimeout: null,
        };
    },

    computed: {
        isRunning(): boolean {
            return Object.keys(this.running).length > 0;
        },

        // one line on the overall state, the worst that applies: problems, then checks that never ran, then all passed
        summary(): { variant: string; message: string } | null {
            const [attention, passed, notRun] = this.groups.map((group) => group.checks);
            const total = attention.length + passed.length + notRun.length;

            if (total === 0) {
                return null;
            }

            if (attention.length > 0) {
                const failed = attention.some((check) => ['ERROR', 'FAILURE'].includes(check.result?.status ?? ''));

                return {
                    variant: failed ? 'critical' : 'attention',
                    message: this.$t(
                        'sw-settings-system-health.summary.attention',
                        { count: attention.length },
                        attention.length,
                    ),
                };
            }

            if (notRun.length > 0) {
                return {
                    variant: 'neutral',
                    message: this.$t('sw-settings-system-health.summary.not-run', { count: notRun.length }, notRun.length),
                };
            }

            const outdated = passed.filter((check) => isOutdated(check)).length;
            const message = this.$t('sw-settings-system-health.summary.passed', { count: total }, total);

            return {
                variant: 'positive',
                message:
                    outdated > 0
                        ? `${message} ${this.$t('sw-settings-system-health.summary.outdated', { count: outdated }, outdated)}`
                        : message,
            };
        },

        tag(): string {
            const tag = this.$route.query.tag;

            return typeof tag === 'string' ? tag : ALL;
        },

        filteredChecks(): SystemHealthCheck[] {
            return this.tag === ALL ? this.checks : this.checks.filter((check) => check.tags.includes(this.tag));
        },

        tagOptions(): Array<{ value: string; label: string }> {
            const tags = [...new Set(this.checks.flatMap((check) => check.tags))].sort();

            return [
                { value: ALL, label: this.$t('sw-settings-system-health.index.filter-all') },
                ...tags.map((tag) => ({
                    value: tag,
                    label: tagLabel(
                        tag,
                        (key) => this.$t(key),
                        (key) => this.$te(key),
                    ),
                })),
            ];
        },

        // the checks by state: problems first and open, passed and not run folded away
        groups(): Array<{ key: string; checks: SystemHealthCheck[] }> {
            const groupOf = (check: SystemHealthCheck): string => {
                if (!check.result) {
                    return 'not-run';
                }

                return needsAttention(check) ? 'attention' : 'passed';
            };

            const sorted = [...this.filteredChecks].sort(
                (a, b) => CATEGORY_ORDER.indexOf(a.category) - CATEGORY_ORDER.indexOf(b.category),
            );

            return GROUPS.map((key) => ({
                key,
                checks: sorted.filter((check) => groupOf(check) === key),
            }));
        },
    },

    created() {
        void this.loadChecks();
    },

    beforeUnmount() {
        this.stopPolling();
    },

    methods: {
        async loadChecks(): Promise<void> {
            this.isLoading = true;

            try {
                this.checks = await this.systemHealthApiService.getChecks();
            } catch {
                this.notifyError();

                return;
            } finally {
                this.isLoading = false;
            }

            // a check without a result, or with one older than its TTL, runs again
            const due = this.checks.filter((check) => !check.result || isOutdated(check)).map((check) => check.name);
            if (due.length > 0) {
                void this.run(due);
            }
        },

        /**
         * Starts the checks with the given names, or all of them without names.
         */
        async run(names: string[] | null = null): Promise<void> {
            const started = this.checks.filter((check) => names === null || names.includes(check.name));
            started.forEach((check) => {
                this.running = { ...this.running, [check.name]: check.result?.checkedAt ?? null };
            });

            try {
                await this.systemHealthApiService.run(names);
            } catch {
                this.running = {};
                this.notifyError();

                return;
            }

            this.schedulePoll();
        },

        schedulePoll(): void {
            this.stopPolling();
            this.pollTimeout = setTimeout(() => {
                void this.poll();
            }, POLL_INTERVAL_MS);
        },

        async poll(): Promise<void> {
            let polled: SystemHealthCheck[];
            try {
                // only the started checks, so the web checks do not run again on every poll
                polled = await this.systemHealthApiService.getChecks(Object.keys(this.running));
            } catch {
                this.running = {};
                this.notifyError();

                return;
            }

            this.checks = this.checks.map((check) => polled.find((candidate) => candidate.name === check.name) ?? check);
            this.settleRunning();
        },

        // a check is done once its result is newer than the one it had when it was started
        settleRunning(): void {
            this.running = Object.fromEntries(
                Object.entries(this.running).filter(([name, previous]) => {
                    const check = this.checks.find((candidate) => candidate.name === name);

                    return !!check && (check.result?.checkedAt ?? null) === previous;
                }),
            );

            if (this.isRunning) {
                this.schedulePoll();
            }
        },

        stopPolling(): void {
            if (this.pollTimeout) {
                clearTimeout(this.pollTimeout);
                this.pollTimeout = null;
            }
        },

        toggleGroup(key: string): void {
            if (!this.groups.find((group) => group.key === key)?.checks.length) {
                return;
            }

            this.openGroups = this.openGroups.includes(key)
                ? this.openGroups.filter((group) => group !== key)
                : [...this.openGroups, key];
        },

        toggleCheck(name: string): void {
            this.openCheck = this.openCheck === name ? null : name;
        },

        setTag(tag: string | null): void {
            void this.$router.replace({ query: { ...this.$route.query, tag: tag || undefined } });
        },

        notifyError(): void {
            Shopware.Store.get('notification').createNotification({
                variant: 'critical',
                message: this.$t('sw-settings-system-health.index.loading-error'),
            });
        },
    },
});
