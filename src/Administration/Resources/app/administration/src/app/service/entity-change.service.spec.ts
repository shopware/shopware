/**
 * @sw-package framework
 */
import type { Extension } from 'src/app/store/extensions.store';
import EntityChangeService, { deletedIds } from './entity-change.service';

const extension: Extension = { name: 'Copilot', baseUrl: 'https://app.example', permissions: {}, type: 'app' };

describe('src/app/service/entity-change.service.ts', () => {
    /** @characterization */
    it('should hand each subscriber the changes to its entity of one message at once', () => {
        const service = new EntityChangeService();
        const listener = jest.fn();
        service.subscribe('product', listener);

        service.publish(
            [
                { entity: 'product', ids: ['a'], operation: 'upsert' },
                { entity: 'category', ids: ['b'], operation: 'upsert' },
                { entity: 'product', ids: ['c'], operation: 'delete' },
            ],
            extension,
        );

        expect(listener).toHaveBeenCalledTimes(1);
        expect(listener).toHaveBeenCalledWith({
            changes: [
                { entity: 'product', ids: ['a'], operation: 'upsert' },
                { entity: 'product', ids: ['c'], operation: 'delete' },
            ],
            extension,
        });
    });

    /** @characterization */
    it('should not notify subscribers of entities the message does not change', () => {
        const service = new EntityChangeService();
        const listener = jest.fn();
        service.subscribe('category', listener);

        service.publish([{ entity: 'product', ids: ['a'], operation: 'upsert' }], extension);

        expect(listener).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('should not notify subscribers that unsubscribed', () => {
        const service = new EntityChangeService();
        const listener = jest.fn();
        const unsubscribe = service.subscribe('product', listener);

        unsubscribe();
        service.publish([{ entity: 'product', ids: ['a'], operation: 'upsert' }], extension);

        expect(listener).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('should notify the other subscribers and log the error when a subscriber throws', () => {
        const logError = jest.spyOn(console, 'error').mockImplementation();
        const service = new EntityChangeService();
        const listener = jest.fn();
        service.subscribe('product', () => {
            throw new Error('refetch failed');
        });
        service.subscribe('product', listener);

        service.publish([{ entity: 'product', ids: ['a'], operation: 'upsert' }], extension);

        expect(listener).toHaveBeenCalled();
        expect(logError).toHaveBeenCalledWith(expect.any(String), new Error('refetch failed'));
    });

    /** @characterization */
    it('should list the IDs that changes report as deleted', () => {
        const changes = [
            { entity: 'category', ids: ['a', 'b'], operation: 'delete' as const },
            { entity: 'category', ids: ['c'], operation: 'upsert' as const },
            { entity: 'category', ids: ['d'], operation: 'delete' as const },
        ];

        expect(deletedIds(changes)).toEqual(['a', 'b', 'd']);
    });
});
