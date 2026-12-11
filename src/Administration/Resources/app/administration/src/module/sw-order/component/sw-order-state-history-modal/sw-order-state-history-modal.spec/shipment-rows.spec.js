import { createWrapper, getCollection, orderProp } from './fixtures';

/**
 * @sw-package checkout
 */

const state = (technicalName) => ({ technicalName, translated: { name: technicalName } });

const delivery = (id, position, totalPrice, currentState) => ({
    id,
    position,
    shippingCosts: { totalPrice },
    stateMachineState: state(currentState),
    getEntityName: () => 'order_delivery',
});

const deliveryTransition = (referencedId, from, to, createdAt) => ({
    entityName: 'order_delivery',
    referencedId,
    fromStateMachineState: state(from),
    toStateMachineState: state(to),
    createdAt,
});

const firstShipment = delivery('first-shipment', 1, 4.99, 'shipped');
const secondShipment = delivery('second-shipment', 2, 4.99, 'in_progress');
const shippingDiscount = delivery('shipping-discount', 3, -4.99, 'cancelled');

// Loaded in another order than the shipment cards number them, with a shipping discount in between.
const order = {
    ...orderProp,
    transactions: getCollection('order_transaction', [orderProp.transactions.first()]),
    primaryOrderDeliveryId: firstShipment.id,
    deliveries: getCollection('order_delivery', [
        secondShipment,
        shippingDiscount,
        firstShipment,
    ]),
};

const history = [
    deliveryTransition(firstShipment.id, 'open', 'shipped', '2022-10-12T10:00:00.000+00:00'),
    deliveryTransition(shippingDiscount.id, 'open', 'cancelled', '2022-10-12T11:00:00.000+00:00'),
    deliveryTransition(secondShipment.id, 'open', 'in_progress', '2022-10-12T12:00:00.000+00:00'),
];

async function renderRows(orderWithDeliveries, stateHistory) {
    const wrapper = await createWrapper({}, orderWithDeliveries, stateHistory);
    await flushPromises();

    return wrapper.findAll('.sw-data-grid__body .sw-data-grid__row').map((row) => ({
        entity: row.find('.sw-data-grid__cell--entity').text(),
        delivery: row.findAll('.sw-data-grid__cell--delivery .sw-label').map((label) => label.text()),
    }));
}

describe('src/module/sw-order/component/sw-order-state-history-modal: shipment rows', () => {
    /**
     * Every delivery transition moved one shared shipping state, so shipment 2 going to in progress after
     * shipment 1 was shipped read like one delivery going back from shipped to in progress.
     * @regression
     * @see https://github.com/shopware/shopware/issues/18265
     */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'should name the changed shipment and show the state of every shipment in every row',
        async () => {
            const rows = await renderRows(order, history);

            expect(rows).toEqual([
                {
                    entity: 'global.entities.order',
                    delivery: [
                        'open',
                        'open',
                    ],
                },
                {
                    entity: 'global.entities.order_delivery 1',
                    delivery: [
                        'shipped',
                        'open',
                    ],
                },
                {
                    entity: 'global.entities.order_delivery 2',
                    delivery: [
                        'shipped',
                        'in_progress',
                    ],
                },
            ]);
        },
    );

    /**
     * Every row listed every shipment, so the rows before a shipment was split off already showed it.
     * @regression
     * @see https://github.com/shopware/shopware/issues/18265
     */
    it.activeFeatureFlags(['v6.8.0.0'])('should list a shipment split off later only from its creation', async () => {
        const splitShipment = {
            ...delivery('split-shipment', 2, 4.99, 'in_progress'),
            createdAt: '2022-10-12T11:00:00.000+00:00',
        };

        const rows = await renderRows(
            {
                ...order,
                deliveries: getCollection('order_delivery', [
                    firstShipment,
                    splitShipment,
                ]),
            },
            [
                history[0],
                deliveryTransition(splitShipment.id, 'open', 'in_progress', '2022-10-12T12:00:00.000+00:00'),
            ],
        );

        expect(rows).toEqual([
            {
                entity: 'global.entities.order',
                delivery: ['open'],
            },
            {
                entity: 'global.entities.order_delivery 1',
                delivery: ['shipped'],
            },
            {
                entity: 'global.entities.order_delivery 2',
                delivery: [
                    'shipped',
                    'open',
                ],
            },
            {
                entity: 'global.entities.order_delivery 2',
                delivery: [
                    'shipped',
                    'in_progress',
                ],
            },
        ]);
    });

    /**
     * A shipment whose own state changed before its creation date, as imported orders can have,
     * got a creation row that put it back to its first state.
     * @regression
     * @see https://github.com/shopware/shopware/issues/18265
     */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'should list a shipment that changed before its creation date from the start',
        async () => {
            const importedShipment = {
                ...delivery('imported-shipment', 2, 4.99, 'in_progress'),
                createdAt: '2022-10-12T13:00:00.000+00:00',
            };

            const rows = await renderRows(
                {
                    ...order,
                    deliveries: getCollection('order_delivery', [
                        firstShipment,
                        importedShipment,
                    ]),
                },
                [
                    history[0],
                    deliveryTransition(importedShipment.id, 'open', 'in_progress', '2022-10-12T12:00:00.000+00:00'),
                ],
            );

            expect(rows.map((row) => row.delivery)).toEqual([
                [
                    'open',
                    'open',
                ],
                [
                    'shipped',
                    'open',
                ],
                [
                    'shipped',
                    'in_progress',
                ],
            ]);
        },
    );

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])('should start a shipment without history from its current state', async () => {
        const rows = await renderRows(order, [history[0]]);

        expect(rows.map((row) => row.delivery)).toEqual([
            [
                'open',
                'in_progress',
            ],
            [
                'shipped',
                'in_progress',
            ],
        ]);
    });

    /** @characterization */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'should start a single shipment from its own state, not from a shipping discount',
        async () => {
            const rows = await renderRows(
                {
                    ...order,
                    deliveries: getCollection('order_delivery', [
                        shippingDiscount,
                        firstShipment,
                    ]),
                },
                [],
            );

            expect(rows).toEqual([
                {
                    entity: 'global.entities.order',
                    delivery: ['shipped'],
                },
            ]);
        },
    );

    /**
     * With a single shipment every delivery transition moved the shipping state,
     * so a shipping discount being cancelled read like the shipment being cancelled.
     * @regression
     * @see https://github.com/shopware/shopware/issues/18265
     */
    it.activeFeatureFlags(['v6.8.0.0'])(
        'should leave out the history of a shipping discount next to a single shipment',
        async () => {
            const rows = await renderRows(
                {
                    ...order,
                    deliveries: getCollection('order_delivery', [
                        shippingDiscount,
                        firstShipment,
                    ]),
                },
                history.slice(0, 2),
            );

            expect(rows).toEqual([
                {
                    entity: 'global.entities.order',
                    delivery: ['open'],
                },
                {
                    entity: 'global.entities.order_delivery',
                    delivery: ['shipped'],
                },
            ]);
        },
    );

    /** @characterization */
    it.deprecated('v6.8.0.0')('should keep one running delivery state without the major flag', async () => {
        const rows = await renderRows(order, history);

        expect(rows).toEqual([
            {
                entity: 'global.entities.order',
                delivery: ['open'],
            },
            {
                entity: 'global.entities.order_delivery',
                delivery: ['shipped'],
            },
            {
                entity: 'global.entities.order_delivery',
                delivery: ['cancelled'],
            },
            {
                entity: 'global.entities.order_delivery',
                delivery: ['in_progress'],
            },
        ]);
    });
});
