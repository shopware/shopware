/**
 * @sw-package framework
 */
import { data } from '@shopware-ag/meteor-admin-sdk';
import type { EntityChange } from 'src/app/service/entity-change.service';
import type { Extension } from 'src/app/store/extensions.store';
import initializeEntityChange from 'src/app/init/entity-change.init';

const APP_ORIGIN = 'https://app.example';
const productChange: EntityChange = { entity: 'product', ids: ['product-id'], operation: 'upsert' };

describe('src/app/init/entity-change.init.ts', () => {
    const listener = jest.fn();

    beforeAll(() => {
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

    // Sends through the SDK channel; jsdom delivers messages without an origin, so they get the given one.
    function notifyFrom(origin: string, changes: unknown): Promise<void> {
        jest.spyOn(window, 'postMessage').mockImplementation((message: unknown) => {
            window.dispatchEvent(new MessageEvent('message', { data: message, origin }));
        });

        return data.notifyEntitiesChanged({ changes: changes as EntityChange[] });
    }

    /** @characterization */
    it('should hand the changes of an app with a privilege on product to product subscribers', async () => {
        registerApp();

        await notifyFrom(APP_ORIGIN, [productChange]);

        expect(listener).toHaveBeenCalledWith({
            changes: [productChange],
            extension: Shopware.Store.get('extensions').extensionsState.Copilot,
        });
    });

    /** @characterization */
    it('should answer without waiting for the subscribers to refetch', async () => {
        registerApp();
        listener.mockReturnValueOnce(new Promise(() => {}));

        await expect(notifyFrom(APP_ORIGIN, [productChange])).resolves.toBeNull();
    });

    /** @characterization */
    it('should drop and log entities the app holds no privilege on', async () => {
        const warn = jest.spyOn(console, 'warn').mockImplementation();
        const categoryChange: EntityChange = { entity: 'category', ids: ['category-id'], operation: 'delete' };
        registerApp({ permissions: { update: ['category'], additional: ['product'] } });
        const categoryListener = jest.fn();
        const unsubscribe = Shopware.Service('entityChangeService').subscribe('category', categoryListener);

        await notifyFrom(APP_ORIGIN, [productChange, categoryChange]);
        unsubscribe();

        expect(listener).not.toHaveBeenCalled();
        expect(categoryListener).toHaveBeenCalledWith(expect.objectContaining({ changes: [categoryChange] }));
        expect(warn).toHaveBeenCalledWith(expect.stringContaining('no privilege on "product"'), productChange);
    });

    /** @characterization */
    it('should count the wildcard as a privilege on every entity', async () => {
        registerApp({ permissions: { delete: ['*'] } });

        await notifyFrom(APP_ORIGIN, [productChange]);

        expect(listener).toHaveBeenCalledWith(expect.objectContaining({ changes: [productChange] }));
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
        expect(warn).toHaveBeenCalledWith(expect.stringContaining(`no active app has the origin "${APP_ORIGIN}"`));
    });

    /** @characterization */
    it('should ignore messages from inactive apps', async () => {
        jest.spyOn(console, 'warn').mockImplementation();
        registerApp({ active: false });

        await notifyFrom(APP_ORIGIN, [productChange]);

        expect(listener).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('should find the app among extensions without a valid base url', async () => {
        registerApp({ name: 'PluginWithoutUrl', baseUrl: '' });
        registerApp();

        await notifyFrom(APP_ORIGIN, [productChange]);

        expect(listener).toHaveBeenCalledWith(expect.objectContaining({ changes: [productChange] }));
    });
});
