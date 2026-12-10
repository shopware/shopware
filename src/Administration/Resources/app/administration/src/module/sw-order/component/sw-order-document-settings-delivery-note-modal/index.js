import template from './sw-order-document-settings-delivery-note-modal.html.twig';
import { getShipments } from '../../order-delivery.helper';

/**
 * @sw-package after-sales
 * @deprecated tag:v6.9.0 - Removed with document generation v1.
 */
export default {
    template,

    deprecated: {
        version: 'v6.9.0.0',
        comment: 'Removed with document generation v1.',
    },

    emits: ['loading-document', 'loading-preview'],

    data() {
        return {
            documentConfig: {
                custom: {
                    deliveryDate: new Date().toISOString(),
                    deliveryNoteDate: new Date().toISOString(),
                },
                documentNumber: '',
                documentComment: '',
                documentDate: '',
            },
        };
    },

    created() {
        this.createdComponent();
    },

    computed: {
        documentPreconditionsFulfilled() {
            return this.documentConfig.custom.deliveryDate && this.documentConfig.custom.deliveryNoteDate;
        },

        shipmentOptions() {
            const shipments = getShipments(this.order);

            if (shipments.length < 2) {
                return [];
            }

            return [
                { value: '', label: this.$t('sw-order.documentModal.labelWholeOrder') },
                ...shipments.map((shipment, index) => ({
                    value: shipment.id,
                    label: this.$t('sw-order.detailDeliveries.cardTitleItems', { count: index + 1 }),
                })),
            ];
        },

        orderDeliveryId: {
            get() {
                return this.documentConfig.custom.orderDeliveryId ?? '';
            },
            set(orderDeliveryId) {
                if (orderDeliveryId) {
                    this.documentConfig.custom.orderDeliveryId = orderDeliveryId;

                    return;
                }

                delete this.documentConfig.custom.orderDeliveryId;
            },
        },
    },

    methods: {
        onCreateDocument(additionalAction = false) {
            this.$emit('loading-document');

            if (!this.isTestOrder && this.documentNumberPreview === this.documentConfig.documentNumber) {
                this.numberRangeService
                    .reserve(`document_${this.currentDocumentType.technicalName}`, this.order.salesChannelId, false)
                    .then((response) => {
                        this.documentConfig.custom.deliveryNoteNumber = response.number;
                        if (response.number !== this.documentConfig.documentNumber) {
                            this.createNotificationInfo({
                                message: this.$t('sw-order.documentCard.info.DOCUMENT__NUMBER_WAS_CHANGED'),
                            });
                        }
                        this.documentConfig.documentNumber = response.number;
                        this.callDocumentCreate(additionalAction);
                    });
            } else {
                this.documentConfig.custom.deliveryNoteNumber = this.documentConfig.documentNumber;
                this.callDocumentCreate(additionalAction);
            }
        },

        onPreview(fileType = 'pdf') {
            this.$emit('loading-preview');
            this.documentConfig.custom.deliveryNoteNumber = this.documentConfig.documentNumber;
            this.$super('onPreview', fileType);
        },
    },
};
