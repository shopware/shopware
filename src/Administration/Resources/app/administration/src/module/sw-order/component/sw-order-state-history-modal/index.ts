import './sw-order-state-history-modal.scss';
import type RepositoryType from 'src/core/data/repository.data';
import type CriteriaType from 'src/core/data/criteria.data';
import template from './sw-order-state-history-modal.html.twig';
import { getShipments } from '../../order-delivery.helper';

/**
 * @sw-package checkout
 */

const { Component, Mixin } = Shopware;
const { Criteria } = Shopware.Data;

interface StateMachineHistoryData {
    order: Entity<'state_machine_state'>;
    transaction: Entity<'state_machine_state'>;
    delivery: Entity<'state_machine_state'>;
    shipmentStates: Array<Entity<'state_machine_state'> | undefined>;
    createdAt: string;
    user?: {
        username: string;
        email: string;
    };
    integration?: {
        label: string;
    };
    entity: string;
    referencedId?: string;
    internalComment?: string;
    sourceType?: string;
}

interface CombinedStates {
    order: Entity<'state_machine_state'>;
    ['order_transaction']: Entity<'state_machine_state'>;
    ['order_delivery']: Entity<'state_machine_state'>;
    shipmentStates: Array<Entity<'state_machine_state'> | undefined>;
}

// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default Component.wrapComponentConfig({
    template,

    inject: ['repositoryFactory', 'stateStyleDataProviderService'],

    emits: ['modal-close'],

    mixins: [Mixin.getByName('notification')],

    props: {
        order: {
            type: Object as PropType<Entity<'order'>>,
            required: true,
        },
        /** @deprecated tag:v6.8.0 - will be removed without replacment */
        isLoading: {
            type: Boolean,
            required: false,
            default: false,
            deprecated: {
                version: 'v6.8.0.0',
                comment: 'Will be removed without replacement.',
            },
        },
    },

    data(): {
        dataSource: StateMachineHistoryData[];
        limit: number;
        page: number;
        total: number;
        steps: number[];
    } {
        return {
            dataSource: [],
            limit: 10,
            page: 1,
            /** @deprecated tag:v6.8.0 - Will be removed, use `dataSource.length` instead. */
            total: 0,
            steps: [5, 10, 25],
        };
    },

    computed: {
        stateMachineHistoryRepository(): RepositoryType<'state_machine_history'> {
            return this.repositoryFactory.create('state_machine_history');
        },

        stateHistory(): StateMachineHistoryData[] {
            const start = (this.page - 1) * this.limit;

            return this.dataSource.slice(start, start + this.limit);
        },

        stateMachineHistoryCriteria(): CriteriaType {
            const criteria = new Criteria(1, null);

            const entityIds = [
                this.order.id,
                ...(this.order.transactions ?? []).map((transaction) => {
                    return transaction.id;
                }),
                ...(this.order.deliveries ?? []).map((delivery) => {
                    return delivery.id;
                }),
            ];

            criteria.addFilter(Criteria.equalsAny('state_machine_history.referencedId', entityIds));
            criteria.addFilter(
                Criteria.equalsAny('state_machine_history.entityName', ['order', 'order_transaction', 'order_delivery']),
            );
            criteria.addAssociation('fromStateMachineState');
            criteria.addAssociation('toStateMachineState');
            criteria.addAssociation('user');
            criteria.addAssociation('integration');
            criteria.addSorting({
                field: 'state_machine_history.createdAt',
                order: 'ASC',
                naturalSorting: false,
            });

            return criteria;
        },

        columns(): Array<{ property: string; label: string }> {
            return [
                {
                    property: 'createdAt',
                    label: this.$t('sw-order.stateHistoryModal.column.createdAt'),
                },
                {
                    property: 'entity',
                    label: this.$t('sw-order.stateHistoryModal.column.entity'),
                },
                {
                    property: 'user',
                    label: this.$t('sw-order.stateHistoryModal.column.user'),
                },
                {
                    property: 'transaction',
                    label: this.$t('sw-order.stateHistoryModal.column.transaction'),
                },
                {
                    property: 'delivery',
                    label: this.$t('sw-order.stateHistoryModal.column.delivery'),
                },
                {
                    property: 'order',
                    label: this.$t('sw-order.stateHistoryModal.column.order'),
                },
                {
                    property: 'internalComment',
                    label: this.$t('sw-order.stateHistoryModal.column.internalComment'),
                },
            ];
        },

        shipments(): Entity<'order_delivery'>[] {
            return getShipments(this.order);
        },

        hasMultipleShipments(): boolean {
            return this.shipments.length > 1;
        },

        hasMultipleTransactions(): boolean {
            return (this.order?.transactions?.filter((v, idx, a) => a.indexOf(v) === idx)?.length ?? 0) > 1;
        },

        statesLoading: {
            get(): boolean {
                return Shopware.Store.get('swOrderDetail').loading.states;
            },
            set(value: boolean): void {
                Shopware.Store.get('swOrderDetail').setLoading(['states', value]);
            },
        },
    },

    created() {
        this.createdComponent();
    },

    methods: {
        createdComponent(): void {
            void this.loadHistory();
        },

        async loadHistory(): Promise<void> {
            this.statesLoading = true;

            try {
                await this.getStateHistoryEntries();
            } catch (error: unknown) {
                // @ts-expect-error
                // eslint-disable-next-line @typescript-eslint/no-unsafe-member-access,@typescript-eslint/no-unsafe-assignment
                const errorMessage = error?.response?.data?.errors?.[0]?.detail || '';

                this.createNotificationError({
                    // eslint-disable-next-line @typescript-eslint/no-unsafe-assignment
                    message: errorMessage,
                });
            } finally {
                this.statesLoading = false;
            }
        },

        getStateHistoryEntries(): Promise<EntityCollection<'state_machine_history'>> {
            return this.stateMachineHistoryRepository.search(this.stateMachineHistoryCriteria).then((fetchedEntries) => {
                this.dataSource = this.buildStateHistory(fetchedEntries);
                // @deprecated tag:v6.8.0 - Kept in sync only so `total` stays usable until it is removed.
                this.total = this.dataSource.length;
                return Promise.resolve(fetchedEntries);
            });
        },

        buildStateHistory(allEntries: EntityCollection<'state_machine_history'>): StateMachineHistoryData[] {
            const initialStates = new Map<string, Entity<'state_machine_state'> | undefined>();

            allEntries.forEach((entry) => {
                if (!initialStates.has(entry.entityName)) {
                    initialStates.set(entry.entityName, entry.fromStateMachineState);
                }
            });

            const followsShipmentsOnly = Shopware.Feature.isActive('v6.8.0.0');
            const timeline = [
                ...this.getShipmentCreations(allEntries),
                ...this.getTransactionCreations(allEntries),
                ...allEntries,
            ].sort((a, b) => this.getEntryTime(a) - this.getEntryTime(b));
            const shipmentStates = followsShipmentsOnly ? this.getStartShipmentStates(timeline) : [];

            const states = {
                order: initialStates.get('order') ?? this.order.stateMachineState,
                order_transaction:
                    initialStates.get('order_transaction') ?? this.order.transactions?.last()?.stateMachineState,
                order_delivery: initialStates.get('order_delivery') ?? this.shipments[0]?.stateMachineState,
                shipmentStates,
            };

            const entries = [] as Array<StateMachineHistoryData>;

            // @ts-expect-error - states exists
            // Prepend start state
            entries.push(this.createEntry(states, this.order));

            const knownTransactionIds: string[] = [];
            timeline.forEach((entry: Entity<'state_machine_history'>) => {
                if (entry.entityName === 'order_delivery' && followsShipmentsOnly) {
                    const shipmentIndex = this.getShipmentIndex(entry.referencedId);

                    if (shipmentIndex < 0) {
                        return;
                    }

                    states.shipmentStates = states.shipmentStates.with(shipmentIndex, entry.toStateMachineState);
                }

                if (entry.entityName === 'order_transaction' && !knownTransactionIds.includes(entry.referencedId)) {
                    if (knownTransactionIds.length > 0 && !this.order.transactions?.get(entry.referencedId)) {
                        entries.push(
                            this.createEntry(
                                {
                                    ...states,
                                    // @ts-expect-error - states exists
                                    order_transaction: entry.fromStateMachineState,
                                },
                                entry,
                                true,
                            ),
                        );
                    }

                    knownTransactionIds.push(entry.referencedId);
                }

                // @ts-expect-error - the entityName has to be order, order_transaction or order_delivery
                states[entry.entityName] = entry.toStateMachineState;
                // @ts-expect-error - states exists
                entries.push(this.createEntry(states, entry));
            });

            return entries;
        },

        createEntry(
            states: CombinedStates,
            entry: Entity<'state_machine_history'> | Entity<'order'> | Entity<'order_transaction'>,
            hideUser = false,
        ): StateMachineHistoryData {
            return {
                order: states.order,
                transaction: states.order_transaction,
                delivery: states.shipmentStates[0] ?? states.order_delivery,
                shipmentStates: states.shipmentStates,
                createdAt: 'orderDateTime' in entry ? entry.orderDateTime : entry.createdAt,
                user: !hideUser && 'user' in entry ? entry.user : undefined,
                integration: 'integration' in entry ? entry.integration : undefined,
                entity: 'entityName' in entry ? entry.entityName : entry.getEntityName(),
                referencedId: 'referencedId' in entry ? entry.referencedId : entry.id,
                internalComment: 'internalComment' in entry ? entry.internalComment : undefined,
                sourceType: !hideUser && 'sourceType' in entry ? entry.sourceType : undefined,
            };
        },

        getVariantState(entity: string, state: Entity<'state_machine_state'>): string {
            return this.stateStyleDataProviderService.getStyle(`${entity}.state`, state.technicalName).variant;
        },

        onClose(): void {
            this.$emit('modal-close');
        },

        onPageChange({ page, limit }: { page: number; limit: number }): void {
            this.page = page;
            this.limit = limit;
        },

        enumerateTransaction(item: StateMachineHistoryData): string {
            if (item.entity !== 'order_transaction' || !this.hasMultipleTransactions) {
                return '';
            }

            const idx = this.order.transactions?.findIndex((transaction) => transaction.id === item.referencedId) ?? -1;

            return String(idx >= 0 ? idx + 1 : '');
        },

        enumerateShipment(item: StateMachineHistoryData): string {
            if (item.entity !== 'order_delivery' || !this.hasMultipleShipments) {
                return '';
            }

            const shipmentIndex = this.getShipmentIndex(item.referencedId);

            return shipmentIndex >= 0 ? String(shipmentIndex + 1) : '';
        },

        getShipmentIndex(deliveryId?: string): number {
            return this.shipments.findIndex((shipment) => shipment.id === deliveryId);
        },

        getShipmentCreations(allEntries: EntityCollection<'state_machine_history'>): Entity<'state_machine_history'>[] {
            if (!this.hasMultipleShipments) {
                return [];
            }

            // Not the order's createdAt: the order detail's draft version resets it
            const firstStateChange = Date.parse(allEntries[0]?.createdAt);

            return this.shipments.flatMap((shipment) => {
                const createdAt = Date.parse(shipment.createdAt);
                const firstOwnChange = allEntries.find((entry) => entry.referencedId === (shipment.id as string));
                const createdAfterFirstStateChange = createdAt > firstStateChange;
                const changedBeforeCreation = !!firstOwnChange && Date.parse(firstOwnChange.createdAt) < createdAt;

                if (!createdAfterFirstStateChange || changedBeforeCreation) {
                    return [];
                }

                return [
                    {
                        entityName: 'order_delivery',
                        referencedId: shipment.id as string,
                        createdAt: shipment.createdAt,
                        toStateMachineState: firstOwnChange?.fromStateMachineState ?? shipment.stateMachineState,
                    } as Entity<'state_machine_history'>,
                ];
            });
        },

        /** @private */
        getTransactionCreations(allEntries: EntityCollection<'state_machine_history'>): Entity<'state_machine_history'>[] {
            const transactions = this.order.transactions ?? [];
            const firstChangedTransactionId = allEntries.find(
                (entry) => entry.entityName === 'order_transaction',
            )?.referencedId;

            return transactions.flatMap((transaction) => {
                const transactionId = transaction.id as string;
                const firstOwnChange = allEntries.find((entry) => entry.referencedId === transactionId);
                const isLastTransaction = transaction === transactions.at(-1) && transactions.length > 1;

                if (transactionId === firstChangedTransactionId || (!firstOwnChange && !isLastTransaction)) {
                    return [];
                }

                const firstChangeAt = firstOwnChange?.createdAt;
                const createdAt = transaction.createdAt ?? firstChangeAt;
                // A payment cannot be created after its first change
                const createdAfterFirstChange =
                    !!firstChangeAt && !!createdAt && Date.parse(firstChangeAt) < Date.parse(createdAt);

                return [
                    {
                        entityName: 'order_transaction',
                        referencedId: transactionId,
                        createdAt: createdAfterFirstChange ? firstChangeAt : createdAt,
                        toStateMachineState: firstOwnChange?.fromStateMachineState ?? transaction.stateMachineState,
                    } as Entity<'state_machine_history'>,
                ];
            });
        },

        /** @private */
        getEntryTime(entry: Entity<'state_machine_history'>): number {
            const time = Date.parse(entry.createdAt);

            return Number.isNaN(time) ? Number.POSITIVE_INFINITY : time;
        },

        getStartShipmentStates(
            entries: Entity<'state_machine_history'>[],
        ): Array<Entity<'state_machine_state'> | undefined> {
            return this.shipments.map((shipment) => {
                const firstEntry = entries.find((entry) => entry.referencedId === (shipment.id as string));

                return firstEntry ? firstEntry.fromStateMachineState : shipment.stateMachineState;
            });
        },

        getStateChangeAuthor(item: StateMachineHistoryData): string {
            if (item.user) {
                return item.user.username || item.user.email;
            }
            if (item.integration) {
                const integrationLabel = item.integration.label;
                return `${integrationLabel} (${this.$t('sw-order.stateHistoryModal.labelIntegration')})`;
            }
            if (item.sourceType === 'sales-channel') {
                return this.$t('sw-order.stateHistoryModal.labelCustomer');
            }

            return this.$t('sw-order.stateHistoryModal.labelSystemUser');
        },
    },
});
