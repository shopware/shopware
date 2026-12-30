<?php declare(strict_types=1);

/**
 * The state machines indexed by their technical name. A transition is defined as [action, from state, to state].
 */
return [
    'order.state' => [
        'translations' => [
            'en-GB' => [
                'name' => 'Order state',
            ],
            'de-DE' => [
                'name' => 'Bestellstatus',
            ],
        ],
        'initial_state' => 'open',
        'states' => [
            'open' => [
                'en-GB' => [
                    'name' => 'Open',
                ],
                'de-DE' => [
                    'name' => 'Offen',
                ],
            ],
            'completed' => [
                'en-GB' => [
                    'name' => 'Done',
                ],
                'de-DE' => [
                    'name' => 'Abgeschlossen',
                ],
            ],
            'in_progress' => [
                'en-GB' => [
                    'name' => 'In Progress',
                ],
                'de-DE' => [
                    'name' => 'In Bearbeitung',
                ],
            ],
            'cancelled' => [
                'en-GB' => [
                    'name' => 'Cancelled',
                ],
                'de-DE' => [
                    'name' => 'Abgebrochen',
                ],
            ],
        ],
        'transitions' => [
            [
                'reopen',
                'cancelled',
                'open',
            ],
            [
                'reopen',
                'completed',
                'open',
            ],
            [
                'cancel',
                'in_progress',
                'cancelled',
            ],
            [
                'complete',
                'in_progress',
                'completed',
            ],
            [
                'cancel',
                'open',
                'cancelled',
            ],
            [
                'process',
                'open',
                'in_progress',
            ],
        ],
    ],
    'order_delivery.state' => [
        'translations' => [
            'en-GB' => [
                'name' => 'Delivery state',
            ],
            'de-DE' => [
                'name' => 'Versandstatus',
            ],
        ],
        'initial_state' => 'open',
        'states' => [
            'open' => [
                'en-GB' => [
                    'name' => 'Open',
                ],
                'de-DE' => [
                    'name' => 'Offen',
                ],
            ],
            'cancelled' => [
                'en-GB' => [
                    'name' => 'Cancelled',
                ],
                'de-DE' => [
                    'name' => 'Abgebrochen',
                ],
            ],
            'shipped' => [
                'en-GB' => [
                    'name' => 'Shipped',
                ],
                'de-DE' => [
                    'name' => 'Versandt',
                ],
            ],
            'shipped_partially' => [
                'en-GB' => [
                    'name' => 'Shipped (partially)',
                ],
                'de-DE' => [
                    'name' => 'Teilweise versandt',
                ],
            ],
            'returned' => [
                'en-GB' => [
                    'name' => 'Returned',
                ],
                'de-DE' => [
                    'name' => 'Retour',
                ],
            ],
            'returned_partially' => [
                'en-GB' => [
                    'name' => 'Returned (partially)',
                ],
                'de-DE' => [
                    'name' => 'Teilretour',
                ],
            ],
        ],
        'transitions' => [
            [
                'reopen',
                'cancelled',
                'open',
            ],
            [
                'cancel',
                'open',
                'cancelled',
            ],
            [
                'ship',
                'open',
                'shipped',
            ],
            [
                'ship_partially',
                'open',
                'shipped_partially',
            ],
            [
                'reopen',
                'returned',
                'open',
            ],
            [
                'reopen',
                'returned_partially',
                'open',
            ],
            [
                'retour',
                'returned_partially',
                'returned',
            ],
            [
                'cancel',
                'shipped',
                'cancelled',
            ],
            [
                'reopen',
                'shipped',
                'open',
            ],
            [
                'retour',
                'shipped',
                'returned',
            ],
            [
                'retour_partially',
                'shipped',
                'returned_partially',
            ],
            [
                'cancel',
                'shipped_partially',
                'cancelled',
            ],
            [
                'reopen',
                'shipped_partially',
                'open',
            ],
            [
                'retour',
                'shipped_partially',
                'returned',
            ],
            [
                'retour_partially',
                'shipped_partially',
                'returned_partially',
            ],
            [
                'ship',
                'shipped_partially',
                'shipped',
            ],
        ],
    ],
    'order_transaction.state' => [
        'translations' => [
            'en-GB' => [
                'name' => 'Payment state',
            ],
            'de-DE' => [
                'name' => 'Zahlungsstatus',
            ],
        ],
        'initial_state' => 'open',
        'states' => [
            'open' => [
                'en-GB' => [
                    'name' => 'Open',
                ],
                'de-DE' => [
                    'name' => 'Offen',
                ],
            ],
            'paid' => [
                'en-GB' => [
                    'name' => 'Paid',
                ],
                'de-DE' => [
                    'name' => 'Bezahlt',
                ],
            ],
            'paid_partially' => [
                'en-GB' => [
                    'name' => 'Paid (partially)',
                ],
                'de-DE' => [
                    'name' => 'Teilweise bezahlt',
                ],
            ],
            'cancelled' => [
                'en-GB' => [
                    'name' => 'Cancelled',
                ],
                'de-DE' => [
                    'name' => 'Abgebrochen',
                ],
            ],
            'reminded' => [
                'en-GB' => [
                    'name' => 'Reminded',
                ],
                'de-DE' => [
                    'name' => 'Erinnert',
                ],
            ],
            'refunded' => [
                'en-GB' => [
                    'name' => 'Refunded',
                ],
                'de-DE' => [
                    'name' => 'Erstattet',
                ],
            ],
            'refunded_partially' => [
                'en-GB' => [
                    'name' => 'Refunded (partially)',
                ],
                'de-DE' => [
                    'name' => 'Teilweise erstattet',
                ],
            ],
            'in_progress' => [
                'en-GB' => [
                    'name' => 'In Progress',
                ],
                'de-DE' => [
                    'name' => 'In Bearbeitung',
                ],
            ],
            'failed' => [
                'en-GB' => [
                    'name' => 'Failed',
                ],
                'de-DE' => [
                    'name' => 'Fehlgeschlagen',
                ],
            ],
            'authorized' => [
                'en-GB' => [
                    'name' => 'Authorized',
                ],
                'de-DE' => [
                    'name' => 'Autorisiert',
                ],
            ],
            'chargeback' => [
                'en-GB' => [
                    'name' => 'Chargeback',
                ],
                'de-DE' => [
                    'name' => 'Rückbuchung',
                ],
            ],
            'unconfirmed' => [
                'en-GB' => [
                    'name' => 'Unconfirmed',
                ],
                'de-DE' => [
                    'name' => 'Unbestätigt',
                ],
            ],
        ],
        'transitions' => [
            [
                'cancel',
                'authorized',
                'cancelled',
            ],
            [
                'fail',
                'authorized',
                'failed',
            ],
            [
                'paid',
                'authorized',
                'paid',
            ],
            [
                'paid_partially',
                'authorized',
                'paid_partially',
            ],
            [
                'paid',
                'cancelled',
                'paid',
            ],
            [
                'process_unconfirmed',
                'cancelled',
                'unconfirmed',
            ],
            [
                'refund',
                'cancelled',
                'refunded',
            ],
            [
                'refund_partially',
                'cancelled',
                'refunded_partially',
            ],
            [
                'reopen',
                'cancelled',
                'open',
            ],
            [
                'cancel',
                'chargeback',
                'cancelled',
            ],
            [
                'paid',
                'chargeback',
                'paid',
            ],
            [
                'paid_partially',
                'chargeback',
                'paid_partially',
            ],
            [
                'fail',
                'failed',
                'failed',
            ],
            [
                'paid',
                'failed',
                'paid',
            ],
            [
                'paid_partially',
                'failed',
                'paid_partially',
            ],
            [
                'process',
                'failed',
                'in_progress',
            ],
            [
                'process_unconfirmed',
                'failed',
                'unconfirmed',
            ],
            [
                'reopen',
                'failed',
                'open',
            ],
            [
                'authorize',
                'in_progress',
                'authorized',
            ],
            [
                'cancel',
                'in_progress',
                'cancelled',
            ],
            [
                'fail',
                'in_progress',
                'failed',
            ],
            [
                'paid',
                'in_progress',
                'paid',
            ],
            [
                'paid_partially',
                'in_progress',
                'paid_partially',
            ],
            [
                'reopen',
                'in_progress',
                'open',
            ],
            [
                'authorize',
                'open',
                'authorized',
            ],
            [
                'cancel',
                'open',
                'cancelled',
            ],
            [
                'fail',
                'open',
                'failed',
            ],
            [
                'paid',
                'open',
                'paid',
            ],
            [
                'paid_partially',
                'open',
                'paid_partially',
            ],
            [
                'process',
                'open',
                'in_progress',
            ],
            [
                'process_unconfirmed',
                'open',
                'unconfirmed',
            ],
            [
                'remind',
                'open',
                'reminded',
            ],
            [
                'cancel',
                'paid',
                'cancelled',
            ],
            [
                'chargeback',
                'paid',
                'chargeback',
            ],
            [
                'refund',
                'paid',
                'refunded',
            ],
            [
                'refund_partially',
                'paid',
                'refunded_partially',
            ],
            [
                'reopen',
                'paid',
                'open',
            ],
            [
                'cancel',
                'paid_partially',
                'cancelled',
            ],
            [
                'chargeback',
                'paid_partially',
                'chargeback',
            ],
            [
                'paid',
                'paid_partially',
                'paid',
            ],
            [
                'process',
                'paid_partially',
                'in_progress',
            ],
            [
                'process_unconfirmed',
                'paid_partially',
                'unconfirmed',
            ],
            [
                'refund',
                'paid_partially',
                'refunded',
            ],
            [
                'refund_partially',
                'paid_partially',
                'refunded_partially',
            ],
            [
                'remind',
                'paid_partially',
                'reminded',
            ],
            [
                'reopen',
                'paid_partially',
                'open',
            ],
            [
                'cancel',
                'refunded_partially',
                'cancelled',
            ],
            [
                'refund',
                'refunded_partially',
                'refunded',
            ],
            [
                'reopen',
                'refunded_partially',
                'open',
            ],
            [
                'authorize',
                'reminded',
                'authorized',
            ],
            [
                'cancel',
                'reminded',
                'cancelled',
            ],
            [
                'paid',
                'reminded',
                'paid',
            ],
            [
                'paid_partially',
                'reminded',
                'paid_partially',
            ],
            [
                'process',
                'reminded',
                'in_progress',
            ],
            [
                'process_unconfirmed',
                'reminded',
                'unconfirmed',
            ],
            [
                'reopen',
                'reminded',
                'open',
            ],
            [
                'authorize',
                'unconfirmed',
                'authorized',
            ],
            [
                'cancel',
                'unconfirmed',
                'cancelled',
            ],
            [
                'fail',
                'unconfirmed',
                'failed',
            ],
            [
                'paid',
                'unconfirmed',
                'paid',
            ],
            [
                'paid_partially',
                'unconfirmed',
                'paid_partially',
            ],
            [
                'process',
                'unconfirmed',
                'in_progress',
            ],
            [
                'reopen',
                'unconfirmed',
                'open',
            ],
        ],
    ],
    'order_transaction_capture.state' => [
        'translations' => [
            'en-GB' => [
                'name' => 'Capture state',
            ],
            'de-DE' => [
                'name' => 'Bezahlstatus',
            ],
        ],
        'initial_state' => 'pending',
        'states' => [
            'pending' => [
                'en-GB' => [
                    'name' => 'Pending',
                ],
                'de-DE' => [
                    'name' => 'Ausstehend',
                ],
            ],
            'completed' => [
                'en-GB' => [
                    'name' => 'Complete',
                ],
                'de-DE' => [
                    'name' => 'Abgeschlossen',
                ],
            ],
            'failed' => [
                'en-GB' => [
                    'name' => 'Failed',
                ],
                'de-DE' => [
                    'name' => 'Fehlgeschlagen',
                ],
            ],
        ],
        'transitions' => [
            [
                'reopen',
                'completed',
                'pending',
            ],
            [
                'reopen',
                'failed',
                'pending',
            ],
            [
                'complete',
                'pending',
                'completed',
            ],
            [
                'fail',
                'pending',
                'failed',
            ],
        ],
    ],
    'order_transaction_capture_refund.state' => [
        'translations' => [
            'en-GB' => [
                'name' => 'Refund state',
            ],
            'de-DE' => [
                'name' => 'Erstattungsstatus',
            ],
        ],
        'initial_state' => 'open',
        'states' => [
            'open' => [
                'en-GB' => [
                    'name' => 'Open',
                ],
                'de-DE' => [
                    'name' => 'Offen',
                ],
            ],
            'in_progress' => [
                'en-GB' => [
                    'name' => 'In Progress',
                ],
                'de-DE' => [
                    'name' => 'In Bearbeitung',
                ],
            ],
            'completed' => [
                'en-GB' => [
                    'name' => 'Completed',
                ],
                'de-DE' => [
                    'name' => 'Abgeschlossen',
                ],
            ],
            'failed' => [
                'en-GB' => [
                    'name' => 'Failed',
                ],
                'de-DE' => [
                    'name' => 'Fehlgeschlagen',
                ],
            ],
            'cancelled' => [
                'en-GB' => [
                    'name' => 'Cancelled',
                ],
                'de-DE' => [
                    'name' => 'Abgebrochen',
                ],
            ],
        ],
        'transitions' => [
            [
                'reopen',
                'cancelled',
                'open',
            ],
            [
                'reopen',
                'completed',
                'open',
            ],
            [
                'reopen',
                'failed',
                'open',
            ],
            [
                'cancel',
                'in_progress',
                'cancelled',
            ],
            [
                'complete',
                'in_progress',
                'completed',
            ],
            [
                'fail',
                'in_progress',
                'failed',
            ],
            [
                'cancel',
                'open',
                'cancelled',
            ],
            [
                'complete',
                'open',
                'completed',
            ],
            [
                'fail',
                'open',
                'failed',
            ],
            [
                'process',
                'open',
                'in_progress',
            ],
        ],
    ],
];
