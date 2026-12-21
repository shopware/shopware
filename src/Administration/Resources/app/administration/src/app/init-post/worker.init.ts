// The eslint import resolver vite does not support shared worker imports
import SharedAdminWorker from 'src/core/worker/admin-worker.shared-worker?sharedworker';
import AdminWorker from 'src/core/worker/admin-worker.worker?worker';

import WorkerNotificationListener from 'src/core/worker/worker-notification-listener';
import AdminNotificationWorker from 'src/core/worker/admin-notification-worker';
import type { ApiContext } from '@shopware-ag/meteor-admin-sdk/es/_internals/data/EntityCollection';
import type { App } from 'vue';
import type { LoginService } from '../../core/service/login.service';
import type { ContextStore } from '../store/context.store';
import type { NotificationService, NotificationWorkerOptions } from '../../core/factory/worker-notification.factory';
import type WorkerNotificationFactory from '../../core/factory/worker-notification.factory';
import type { NotificationType } from '../store/notification.store';

type ContextAppConfig = ContextStore['app']['config'];

let enabled = false;
let enabledNotification = false;

/**
 * @sw-package framework
 *
 * Starts the worker
 */
// eslint-disable-next-line sw-deprecation-rules/private-feature-declarations
export default function initializeWorker() {
    const loginService = Shopware.Service('loginService');
    const context = Shopware.Context.app;
    const configService = Shopware.Service('configService');

    if (!Shopware.Feature.isActive('V6_8_0_0')) {
        const workerNotificationFactory = Shopware.Application.getContainer('factory').workerNotification;
        Shopware.Feature.silence('V6_8_0_0', () => {
            registerThumbnailMiddleware(workerNotificationFactory);
        });
    }

    function getConfig() {
        return configService.getConfig().then((response) => {
            Object.entries(response as ContextAppConfig).forEach(([key, value]) => {
                Shopware.Store.get('context').addAppConfigValue({
                    key: key as keyof ContextAppConfig,
                    value,
                });
            });

            if (!Shopware.Feature.isActive('V6_8_0_0')) {
                Shopware.Feature.silence('V6_8_0_0', () => {
                    enableWorkerNotificationListener(loginService, Shopware.Context.api);
                });
            }

            // Enable worker notification listener regardless of the config
            if (!enabledNotification) {
                enableNotificationWorker(loginService);
            }

            if (context.config.adminWorker?.enableAdminWorker && !enabled) {
                enableAdminWorker(loginService, Shopware.Context.api, context.config.adminWorker);
            }
        });
    }

    if (loginService.isLoggedIn()) {
        return getConfig().catch();
    }

    return loginService.addOnLoginListener(getConfig);
}

function enableAdminWorker(
    loginService: LoginService,
    context: ApiContext,
    config: ContextStore['app']['config']['adminWorker'],
) {
    // eslint-disable-next-line @typescript-eslint/no-unsafe-member-access
    const transports = (JSON.parse(JSON.stringify(config))?.transports || []) as string[];

    const getMessage = () => {
        return {
            context: {
                languageId: context.languageId,
                apiResourcePath: context.apiResourcePath,
            },
            bearerAuth: loginService.getBearerAuthentication(),
            host: window.location.origin,
            // Quick fix to lose the reference to the config object, this was causing issues with the worker
            transports,
        };
    };

    if (loginService.isLoggedIn()) {
        getWorker().port.postMessage(getMessage());
    }

    loginService.addOnTokenChangedListener((auth) => {
        getWorker().port.postMessage({
            ...getMessage(),
            ...{ bearerAuth: auth },
        });
    });

    loginService.addOnLogoutListener(() => {
        getWorker().port.postMessage({ type: 'logout' });
    });

    const importExportService = Shopware.Service('importExport');

    importExportService.addOnProgressStartedListener(() => {
        getWorker().port.postMessage({
            ...getMessage(),
            ...{ type: 'consumeReset' },
        });
    });

    enabled = true;
}

// singleton instance of worker
let worker: SharedWorker;

/* istanbul ignore next */
function getWorker(): SharedWorker {
    if (worker) {
        return worker;
    }

    // SharedWorker is not supported in all browsers, especially on mobile devices
    if (typeof SharedWorker === 'undefined') {
        // @ts-expect-error
        worker = new AdminWorker();

        // hack to make the worker api like a shared worker
        // @ts-expect-error
        worker.port = worker;
        worker.port.start = () => {};
    } else {
        worker = new SharedAdminWorker();
    }

    worker.port.start();

    worker.port.onmessage = ({ data }: { data: { [key: string]: unknown } }) => {
        if (data && data.isWorkerError) {
            /**
             * To debug workers visit the following URL in Chrome browser
             * chrome://inspect/#workers
             */
            console.error(data.error);

            return;
        }

        const loginService = Shopware.Service('loginService');

        void loginService.refreshToken();
    };

    return worker;
}

/**
 * @deprecated tag:v6.8.0 - Function will be removed. The increment-based message queue statistics are deprecated.
 */
function enableWorkerNotificationListener(loginService: LoginService, context: ContextStore['api']) {
    Shopware.Feature.triggerDeprecationOrThrow(
        'V6_8_0_0',
        'enableWorkerNotificationListener() is deprecated. The increment-based message queue statistics are deprecated.',
    );

    // The login callbacks run after the caller's `Feature.silence()` has returned.
    const createListener = () => Shopware.Feature.silence('V6_8_0_0', () => new WorkerNotificationListener(context));
    let workerNotificationListener = createListener();

    if (loginService.isLoggedIn()) {
        workerNotificationListener.start();
    }

    loginService.addOnTokenChangedListener(() => {
        workerNotificationListener.terminate();
        workerNotificationListener = createListener();
        workerNotificationListener.start();
    });

    loginService.addOnLogoutListener(() => {
        workerNotificationListener.terminate();
        workerNotificationListener = createListener();
    });
}

function enableNotificationWorker(loginService: LoginService) {
    let notificationWorker = new AdminNotificationWorker();

    if (loginService.isLoggedIn()) {
        notificationWorker.start();
    }

    loginService.addOnTokenChangedListener(() => {
        notificationWorker.terminate();
        notificationWorker = new AdminNotificationWorker();
        notificationWorker.start();
    });

    loginService.addOnLogoutListener(() => {
        notificationWorker.terminate();
        notificationWorker = new AdminNotificationWorker();
    });

    enabledNotification = true;
}

/**
 * @deprecated tag:v6.8.0 - Function will be removed. The increment-based message queue statistics are deprecated.
 */
function registerThumbnailMiddleware(factory: typeof WorkerNotificationFactory) {
    Shopware.Feature.triggerDeprecationOrThrow(
        'V6_8_0_0',
        'registerThumbnailMiddleware() is deprecated. The increment-based message queue statistics are deprecated.',
    );

    const ids = {};

    // Runs only the notification silenced, so a deprecation of the middlewares after it stays visible.
    const silencedNotification: typeof messageQueueNotification = (key, queueIds, next, ...rest) => {
        let callsNext = false;
        Shopware.Feature.silence('V6_8_0_0', () => {
            messageQueueNotification(
                key,
                queueIds,
                () => {
                    callsNext = true;
                },
                ...rest,
            );
        });

        if (callsNext) {
            next();
        }
    };

    factory.register('DalIndexingMessage', {
        name: 'Shopware\\Core\\Framework\\DataAbstractionLayer\\Indexing\\MessageQueue\\IndexerMessage',
        fn: function middleware(next, { entry, $root, notification }) {
            silencedNotification('dalIndexing', ids, next, entry, $root, notification, {
                title: 'global.default.success',
                message: 'global.notification-center.worker-listener.dalIndexing.message',
                success: 'global.notification-center.worker-listener.dalIndexing.messageSuccess',
                foregroundSuccessMessage: 'sw-settings-cache.notifications.index.success',
            });
        },
    });

    factory.register('EsIndexingMessage', {
        name: 'Shopware\\Elasticsearch\\Framework\\Indexing\\IndexingMessage',
        fn: function middleware(next, { entry, $root, notification }) {
            silencedNotification('esIndexing', ids, next, entry, $root, notification, {
                title: 'global.default.success',
                message: 'global.notification-center.worker-listener.esIndexing.message',
                success: 'global.notification-center.worker-listener.esIndexing.messageSuccess',
            });
        },
    });

    factory.register('generateThumbnailsMessage', {
        name: 'Shopware\\Core\\Content\\Media\\Message\\GenerateThumbnailsMessage',
        fn: function middleware(next, { entry, $root, notification }) {
            silencedNotification('thumbnails', ids, next, entry, $root, notification, {
                title: 'global.notification-center.worker-listener.thumbnailGeneration.title',
                message: 'global.notification-center.worker-listener.thumbnailGeneration.message',
                success: 'global.notification-center.worker-listener.thumbnailGeneration.messageSuccess',
            });
        },
    });

    factory.register('PromotionIndexingMessage', {
        name: 'Shopware\\Core\\Checkout\\Promotion\\DataAbstractionLayer\\PromotionIndexingMessage',
        fn: function middleware(next, { entry, $root, notification }) {
            silencedNotification(
                'promotion',
                ids,
                next,
                entry,
                $root,
                notification,
                {
                    title: 'global.notification-center.worker-listener.promotion.title',
                    message: 'global.notification-center.worker-listener.promotion.message',
                    success: 'global.notification-center.worker-listener.promotion.messageSuccess',
                },
                50,
            );
        },
    });

    factory.register('ProductStreamIndexingMessage', {
        name: 'Shopware\\Core\\Content\\ProductStream\\DataAbstractionLayer\\ProductStreamIndexingMessage',
        fn: function middleware(next, { entry, $root, notification }) {
            silencedNotification(
                'productStream',
                ids,
                next,
                entry,
                $root,
                notification,
                {
                    title: 'global.notification-center.worker-listener.productStream.title',
                    message: 'global.notification-center.worker-listener.productStream.message',
                    success: 'global.notification-center.worker-listener.productStream.messageSuccess',
                },
                50,
            );
        },
    });

    factory.register('CategoryIndexingMessage', {
        name: 'Shopware\\Core\\Content\\Category\\DataAbstractionLayer\\CategoryIndexingMessage',
        fn: function middleware(next, { entry, $root, notification }) {
            silencedNotification(
                'category',
                ids,
                next,
                entry,
                $root,
                notification,
                {
                    title: 'global.notification-center.worker-listener.category.title',
                    message: 'global.notification-center.worker-listener.category.message',
                    success: 'global.notification-center.worker-listener.category.messageSuccess',
                },
                50,
            );
        },
    });

    factory.register('MediaIndexingMessage', {
        name: 'Shopware\\Core\\Content\\Media\\DataAbstractionLayer\\MediaIndexingMessage',
        fn: function middleware(next, { entry, $root, notification }) {
            silencedNotification(
                'media',
                ids,
                next,
                entry,
                $root,
                notification,
                {
                    title: 'global.notification-center.worker-listener.media.title',
                    message: 'global.notification-center.worker-listener.media.message',
                    success: 'global.notification-center.worker-listener.media.messageSuccess',
                },
                50,
            );
        },
    });

    factory.register('SalesChannelIndexingMessage', {
        name: 'Shopware\\Core\\System\\SalesChannel\\DataAbstractionLayer\\SalesChannelIndexingMessage',
        fn: function middleware(next, { entry, $root, notification }) {
            silencedNotification(
                'salesChannel',
                ids,
                next,
                entry,
                $root,
                notification,
                {
                    title: 'global.notification-center.worker-listener.salesChannel.title',
                    message: 'global.notification-center.worker-listener.salesChannel.message',
                    success: 'global.notification-center.worker-listener.salesChannel.messageSuccess',
                },
                50,
            );
        },
    });

    factory.register('RuleIndexingMessage', {
        name: 'Shopware\\Core\\Content\\Rule\\DataAbstractionLayer\\RuleIndexingMessage',
        fn: function middleware(next, { entry, $root, notification }) {
            silencedNotification(
                'rule',
                ids,
                next,
                entry,
                $root,
                notification,
                {
                    title: 'global.notification-center.worker-listener.rule.title',
                    message: 'global.notification-center.worker-listener.rule.message',
                    success: 'global.notification-center.worker-listener.rule.messageSuccess',
                },
                50,
            );
        },
    });

    factory.register('ProductIndexingMessage', {
        name: 'Shopware\\Core\\Content\\Product\\DataAbstractionLayer\\ProductIndexingMessage',
        fn: function middleware(next, { entry, $root, notification }) {
            silencedNotification(
                'product',
                ids,
                next,
                entry,
                $root,
                notification,
                {
                    title: 'global.notification-center.worker-listener.product.title',
                    message: 'global.notification-center.worker-listener.product.message',
                    success: 'global.notification-center.worker-listener.product.messageSuccess',
                },
                50,
            );
        },
    });

    factory.register('ElasticSearchIndexingMessage', {
        name: 'Shopware\\Elasticsearch\\Framework\\Indexing\\ElasticsearchIndexingMessage',
        fn: function middleware(next, { entry, $root, notification }) {
            silencedNotification(
                'esIndexing',
                ids,
                next,
                entry,
                $root,
                notification,
                {
                    title: 'global.default.success',
                    message: 'global.notification-center.worker-listener.esIndexing.message',
                    success: 'global.notification-center.worker-listener.esIndexing.messageSuccess',
                },
                50,
            );
        },
    });

    factory.register('ImportExportMessage', {
        name: 'Shopware\\Core\\Content\\ImportExport\\Message\\ImportExportMessage',
        fn: function middleware(next, { entry, $root, notification }) {
            silencedNotification('importExport', ids, next, entry, $root, notification, {
                title: 'global.notification-center.worker-listener.importExport.title',
                message: 'global.notification-center.worker-listener.importExport.message',
                success: 'global.notification-center.worker-listener.importExport.messageSuccess',
            });
        },
    });

    factory.register('FlowIndexingMessage', {
        name: 'Shopware\\Core\\Content\\Flow\\Indexing\\FlowIndexingMessage',
        fn: function middleware(next, { entry, $root, notification }) {
            silencedNotification('flow', ids, next, entry, $root, notification, {
                title: 'global.notification-center.worker-listener.flow.title',
                message: 'global.notification-center.worker-listener.flow.message',
                success: 'global.notification-center.worker-listener.flow.messageSuccess',
            });
        },
    });

    factory.register('NewsletterRecipientIndexingMessage', {
        name: 'Shopware\\Core\\Content\\Newsletter\\DataAbstractionLayer\\NewsletterRecipientIndexingMessage',
        fn: function middleware(next, { entry, $root, notification }) {
            silencedNotification('newsletterRecipient', ids, next, entry, $root, notification, {
                title: 'global.notification-center.worker-listener.newsletterRecipient.title',
                message: 'global.notification-center.worker-listener.newsletterRecipient.message',
                success: 'global.notification-center.worker-listener.newsletterRecipient.messageSuccess',
            });
        },
    });

    return true;
}

/**
 * @deprecated tag:v6.8.0 - Function will be removed. The increment-based message queue statistics are deprecated.
 */
function messageQueueNotification(
    key: string,
    ids: {
        [key: string]: {
            notificationId: string;
            didSendForegroundMessage: boolean;
        };
    },
    next: (name?: string, opts?: NotificationWorkerOptions) => unknown,
    entry: { size: number },
    $root: App<Element>,
    notification: NotificationService,
    messages: {
        title: string;
        message: string;
        success: string;
        foregroundSuccessMessage?: string;
    },
    multiplier = 1,
) {
    Shopware.Feature.triggerDeprecationOrThrow(
        'V6_8_0_0',
        'messageQueueNotification() is deprecated. The increment-based message queue statistics are deprecated.',
    );

    let notificationId = null;
    let didSendForegroundMessage = false;

    if (ids.hasOwnProperty(key)) {
        notificationId = ids[key].notificationId;
        didSendForegroundMessage = ids[key].didSendForegroundMessage;
    }

    if (entry.size) {
        entry.size *= multiplier;
    }

    const config: NotificationType = {
        title: $root.$t(messages.title),
        message: $root.$t(messages.message, entry.size),
        variant: 'info',
        metadata: {
            size: entry.size,
        },
        growl: false,
        isLoading: true,
    };

    // Create a new notification
    if (entry.size && notificationId === null) {
        notificationId = notification.create(config);

        ids[key] = {
            notificationId,
            didSendForegroundMessage: false,
        };
        next();

        return;
    }

    // Update existing notification
    if (notificationId !== null) {
        config.uuid = notificationId;

        if (entry.size === 0) {
            config.title = $root.$t(messages.title);
            config.message = $root.$t(messages.success);
            config.isLoading = false;

            if (messages.foregroundSuccessMessage && !didSendForegroundMessage) {
                const foreground = { ...config };
                foreground.message = $root.$t(messages.foregroundSuccessMessage);
                delete foreground.uuid;
                delete foreground.isLoading;
                foreground.growl = true;
                foreground.variant = 'positive';
                notification.create(foreground);

                ids[key] = {
                    notificationId,
                    didSendForegroundMessage: true,
                };
            }

            delete ids[key];
        }
        notification.update(config);
    }
    next();
}
