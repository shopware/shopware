import type { ContentSystemMappingCandidate } from 'src/core/service/api/content-system-mapping-candidate.api.service';
import { getMappingCandidateTranslation, groupCandidates, type MappingScope } from '../../util/element-mapping.util';
import template from './sw-experience-studio-mapping-modal.html.twig';
import './sw-experience-studio-mapping-modal.scss';

const GROUP_SNIPPET_ROOT = 'sw-experience-studio.detail.elementSettings.mapping.groups';
const SOURCE_SNIPPET_ROOT = 'sw-experience-studio.detail.elementSettings.mapping.sources';

type MappingSourceGroup = {
    key: string;
    scope: MappingScope;
    type: string;
    id: string;
    candidates: ContentSystemMappingCandidate[];
};

/**
 * @private
 * @sw-package discovery
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    props: {
        candidates: {
            type: Array as PropType<ContentSystemMappingCandidate[]>,
            required: true,
        },
        /**
         * The candidates of the item source of the repeated slot enclosing the element, offered in their own groups
         * before the root candidates. Empty outside repeated slots.
         */
        itemCandidates: {
            type: Array as PropType<ContentSystemMappingCandidate[]>,
            required: false,
            default: () => [],
        },
        isLoading: {
            type: Boolean,
            required: false,
            default: false,
        },
        loadError: {
            type: String,
            required: false,
            default: null,
        },
        propertyTitle: {
            type: String,
            required: false,
            default: '',
        },
        currentPath: {
            type: String,
            required: false,
            default: null,
        },
        currentScope: {
            type: String as PropType<MappingScope>,
            required: false,
            default: 'root',
        },
    },

    emits: [
        'select',
        'close',
        'retry',
    ],

    data() {
        return {
            searchTerm: '',
            selectedSourceKey: null as string | null,
        };
    },

    computed: {
        sourceGroups(): MappingSourceGroup[] {
            return [
                ...this.groupBySource(this.filterCandidates(this.itemCandidates, 'item'), 'item'),
                ...this.groupBySource(this.filterCandidates(this.candidates, 'root'), 'root'),
            ];
        },

        activeSourceGroup(): MappingSourceGroup | null {
            if (this.sourceGroups.length === 0) {
                return null;
            }

            const selected = this.sourceGroups.find((group) => group.key === this.selectedSourceKey);
            if (selected) {
                return selected;
            }

            const current = this.sourceGroups.find(
                (group) =>
                    group.scope === this.currentScope &&
                    group.candidates.some((candidate) => candidate.path === this.currentPath),
            );
            if (current) {
                return current;
            }

            return this.sourceGroups[0];
        },

        candidateGroups(): Array<{ group: string; candidates: ContentSystemMappingCandidate[] }> {
            return groupCandidates(this.activeSourceGroup?.candidates ?? []);
        },

        hasCandidates(): boolean {
            return this.candidates.length > 0 || this.itemCandidates.length > 0;
        },

        hasLoadError(): boolean {
            return typeof this.loadError === 'string' && this.loadError.length > 0;
        },

        emptyStateDescription(): string {
            if (this.isLoading) {
                return this.$t('sw-experience-studio.detail.elementSettings.mapping.loadingCandidates');
            }

            if (this.hasLoadError) {
                return this.$t('sw-experience-studio.detail.elementSettings.mapping.loadError');
            }

            return this.hasCandidates
                ? this.$t('sw-experience-studio.detail.elementSettings.mapping.noSearchResults')
                : this.$t('sw-experience-studio.detail.elementSettings.mapping.noCandidates');
        },
    },

    methods: {
        filterCandidates(candidates: ContentSystemMappingCandidate[], scope: MappingScope): ContentSystemMappingCandidate[] {
            const term = this.searchTerm.trim().toLowerCase();

            if (term.length === 0) {
                return candidates;
            }

            return candidates.filter((candidate) => {
                const sourceLabel = this.getSourceLabel(scope, candidate.source.type, candidate.source.id).toLowerCase();

                return (
                    this.getCandidateLabel(candidate).toLowerCase().includes(term) ||
                    candidate.path.toLowerCase().includes(term) ||
                    sourceLabel.includes(term)
                );
            });
        },

        groupBySource(candidates: ContentSystemMappingCandidate[], scope: MappingScope): MappingSourceGroup[] {
            const groups = new Map<string, MappingSourceGroup>();

            for (const candidate of candidates) {
                const key = `${scope}:${candidate.source.type}:${candidate.source.id}`;
                const existingGroup = groups.get(key);

                if (existingGroup) {
                    existingGroup.candidates.push(candidate);
                    continue;
                }

                groups.set(key, {
                    key,
                    scope,
                    type: candidate.source.type,
                    id: candidate.source.id,
                    candidates: [candidate],
                });
            }

            return Array.from(groups.values()).sort((left, right) => {
                if (left.type === 'root' && right.type !== 'root') {
                    return -1;
                }

                if (right.type === 'root' && left.type !== 'root') {
                    return 1;
                }

                return 0;
            });
        },

        getSourceLabel(scope: MappingScope, type: string, id: string): string {
            if (type === 'root') {
                const entityLabelKey = `sw-experience-studio.createWizard.layoutTypes.${id}`;
                const entityLabel = this.$te(entityLabelKey) ? this.$t(entityLabelKey) : id;
                const sourceKey = scope === 'item' ? 'currentItem' : 'rootEntity';

                return `${this.$t(`${SOURCE_SNIPPET_ROOT}.${sourceKey}`)} · ${entityLabel}`;
            }

            return scope === 'item' ? `${this.$t(`${SOURCE_SNIPPET_ROOT}.currentItem`)} · ${type}: ${id}` : `${type}: ${id}`;
        },

        isSelectedSource(group: MappingSourceGroup): boolean {
            return this.activeSourceGroup?.key === group.key;
        },

        onSelectSource(group: MappingSourceGroup): void {
            this.selectedSourceKey = group.key;
        },

        /**
         * Static catalogue labels are snippet keys. Dynamic candidates such as custom fields carry their own
         * localized configuration and prefer it over snippets.
         */
        getCandidateLabel(candidate: ContentSystemMappingCandidate): string {
            const configured = getMappingCandidateTranslation(
                candidate.labelTranslations,
                Shopware.Store.get('session').currentLocale ?? '',
                Shopware.Context.app.fallbackLocale ?? '',
            );

            if (configured !== '') {
                return configured;
            }

            return this.$te(candidate.label) ? this.$t(candidate.label) : candidate.label;
        },

        getCandidateDescription(candidate: ContentSystemMappingCandidate): string {
            const configured = getMappingCandidateTranslation(
                candidate.descriptionTranslations,
                Shopware.Store.get('session').currentLocale ?? '',
                Shopware.Context.app.fallbackLocale ?? '',
            );

            if (configured !== '') {
                return configured;
            }

            return this.$te(candidate.description) ? this.$t(candidate.description) : '';
        },

        getGroupLabel(group: string): string {
            const key = `${GROUP_SNIPPET_ROOT}.${group}`;

            return this.$te(key) ? this.$t(key) : group;
        },

        isSelectedCandidate(candidate: ContentSystemMappingCandidate, scope: MappingScope): boolean {
            return this.currentScope === scope && this.currentPath === candidate.path;
        },

        onSelectCandidate(candidate: ContentSystemMappingCandidate, scope: MappingScope): void {
            this.$emit('select', candidate, scope);
        },

        onClose(): void {
            this.$emit('close');
        },

        onRetry(): void {
            this.$emit('retry');
        },
    },
});
