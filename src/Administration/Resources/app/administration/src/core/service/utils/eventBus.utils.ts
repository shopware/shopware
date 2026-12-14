/**
 * @sw-package framework
 */

import mitt from 'mitt';
import type { TelemetryEvent, EventTypes as TelemetryEventTypes } from '../../telemetry/types';
import type { ConsentEvent, ConsentEventName } from '../../consent/events';

/**
 * The pattern for event names = component name in kebab case followed by the event
 */
interface Events extends Record<string | symbol, unknown> {
    'sw-product-detail-save-finish': undefined;
    'sw-product-detail-save-success': undefined;
    'sw-language-switch-change-application-language': { languageId: EntityKey<'language'> };
    'sw-sales-channel-detail-sales-channel-change': undefined;
    'sw-sales-channel-detail-base-sales-channel-change': undefined;
    'sw-sales-channel-list-add-new-channel': undefined;
    'sw-media-library-item-updated': EntityKey<'media'>;
    'sw-media-library-item-created': EntityKey<'media'>;
    'sw-admin-menu/toggle-offcanvas': boolean;
    telemetry: TelemetryEvent<TelemetryEventTypes>;
    consent: ConsentEvent<ConsentEventName>;
}

const emitter = mitt<Events>();

/**
 * @public
 */
export default emitter;
