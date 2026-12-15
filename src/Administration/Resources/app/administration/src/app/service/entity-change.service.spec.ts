/**
 * @sw-package framework
 */
import type { Extension } from 'src/app/store/extensions.store';
import EntityChangeService from './entity-change.service';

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
        const unsubscribed = jest.fn();
        const unsubscribedByReturn = jest.fn();
        service.subscribe('product', unsubscribed);
        const unsubscribe = service.subscribe('product', unsubscribedByReturn);

        service.unsubscribe('product', unsubscribed);
        unsubscribe();
        service.publish([{ entity: 'product', ids: ['a'], operation: 'upsert' }], extension);

        expect(unsubscribed).not.toHaveBeenCalled();
        expect(unsubscribedByReturn).not.toHaveBeenCalled();
    });

    /** @characterization */
    it('should ignore changes to an entity without subscribers', () => {
        const service = new EntityChangeService();
        service.unsubscribe('product', jest.fn());

        expect(() => {
            service.publish([{ entity: 'product', ids: ['a'], operation: 'upsert' }], extension);
        }).not.toThrow();
    });
});
