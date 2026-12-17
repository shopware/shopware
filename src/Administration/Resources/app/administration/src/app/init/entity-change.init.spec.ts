/**
 * @sw-package framework
 */
import type { EntityChange } from 'src/app/service/entity-change.service';
import type { Extension } from 'src/app/store/extensions.store';
import initializeEntityChange from 'src/app/init/entity-change.init';

const APP_ORIGIN = 'https://app.example';
const productChange: EntityChange = { entity: 'product', ids: ['product-id'], operation: 'upsert' };

type EntityChangeHandler = (data: { changes: unknown }, additional: { _event_: { origin: string } }) => unknown;

describe('src/app/init/entity-change.init.ts', () => {
    const listener = jest.fn();
    let messageType: string;
    let handler: EntityChangeHandler;

    beforeAll(() => {
        jest.spyOn(Shopware.ExtensionAPI, 'handle').mockImplementationOnce((type, callback) => {
            messageType = type;
            handler = callback as unknown as EntityChangeHandler;
            return () => {};
        });
        initializeEntityChange();
        Shopware.Service('entityChangeService').subscribe('product', listener);
    });

    beforeEach(() => {
        Shopware.Store.get('extensions').extensionsState = {};
    });

    function registerApp(app: Partial<Extension> = {}): void {
        Shopware.Store.get('extensions').addExtension({
            name: 'Copilot',
            baseUrl: `${APP_ORIGIN}/admin`,
            permissions: { read: ['product'] },
            type: 'app',
            active: true,
            ...app,
        });
    }

    // Calls the registered handler as the Admin SDK channel does for a message from the origin.
    function notifyFrom(origin: string, changes: unknown): Promise<unknown> {
        return Promise.resolve(handler({ changes }, { _event_: { origin } }));
    }

    /** @characterization */
    it('should hand the changes of an app with a privilege on product to product subscribers', async () => {
        registerApp();

        await notifyFrom(APP_ORIGIN, [productChange]);

        expect(messageType).toBe('dataNotifyEntitiesChanged');
        expect(listener).toHaveBeenCalledWith({
            changes: [productChange],
            extension: Shopware.Store.get('extensions').extensionsState.Copilot,
        });
    });

    /** @characterization */
    it('should answer without waiting for the subscribers to refetch', async () => {
        registerApp();
        listener.mockReturnValueOnce(new Promise(() => {}));

        await expect(notifyFrom(APP_ORIGIN, [productChange])).resolves.toBeUndefined();
    });

    /** @characterization */
    it('should drop and log entities the app holds no privilege on', async () => {
        const warn = jest.spyOn(console, 'warn').mockImplementation();
        registerApp({ permissions: { update: ['category'], additional: ['product'] } });

        await notifyFrom(APP_ORIGIN, [productChange]);

        expect(listener).not.toHaveBeenCalled();
        expect(warn).toHaveBeenCalledWith(expect.stringContaining('no privilege on "product"'), productChange);
    });

    /** @characterization */
    it('should drop and log invalid entries and hand on the valid ones', async () => {
        const warn = jest.spyOn(console, 'warn').mockImplementation();
        registerApp({ permissions: { read: ['*'] } });
        const invalidChanges = [
            null,
            { entity: 'no_such_entity', ids: ['id'], operation: 'upsert' },
            { entity: 'product', ids: [1], operation: 'upsert' },
            { entity: 'product', ids: 'product-id', operation: 'upsert' },
            { entity: 'product', ids: ['product-id'], operation: 'create' },
        ];

        await notifyFrom(APP_ORIGIN, [...invalidChanges, productChange]);

        expect(listener).toHaveBeenCalledWith(expect.objectContaining({ changes: [productChange] }));
        invalidChanges.forEach((change) => {
            expect(warn).toHaveBeenCalledWith(expect.stringContaining('Dropped an invalid change'), change);
        });
    });

    /** @characterization */
    it.each([
        ['an empty', []],
        ['a malformed', 'product'],
    ])('should hand nothing on for %s payload', async (_, changes) => {
        jest.spyOn(console, 'warn').mockImplementation();
        registerApp();

        await notifyFrom(APP_ORIGIN, changes);

        expect(listener).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('should ignore an origin that only shares a prefix with the base url of an app', async () => {
        const warn = jest.spyOn(console, 'warn').mockImplementation();
        registerApp({ baseUrl: `${APP_ORIGIN}.com/admin` });

        await notifyFrom(APP_ORIGIN, [productChange]);

        expect(listener).not.toHaveBeenCalled();
        expect(warn).toHaveBeenCalledWith(expect.stringContaining(`no single active app has the origin "${APP_ORIGIN}"`));
    });
});
