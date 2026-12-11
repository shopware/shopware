/**
 * @sw-package framework
 */

import { mount } from '@vue/test-utils';
import EntityCollection from 'src/core/data/entity-collection.data';
import Criteria from 'src/core/data/criteria.data';
import { useDeletionHost } from 'src/app/composables/hosts/deletion-host';

/* eslint-disable sw-test-rules/no-vm-access -- deletion starts from the bulk modal and the row context menu, both stubbed here */

function createRepository() {
    return {
        search: jest.fn(() =>
            Promise.resolve(new EntityCollection(null, null, null, new Criteria(1, 25), [{ id: 'id1', name: 'item1' }])),
        ),
        delete: jest.fn(() => Promise.resolve()),
        syncDeleted: jest.fn(() => Promise.resolve()),
    };
}

async function createWrapper(repository, deletion) {
    return mount(await wrapTestComponent('sw-entity-listing', { sync: true }), {
        props: {
            columns: [{ property: 'name', label: 'Name' }],
            dataSource: new EntityCollection(null, null, null, new Criteria(1, 25), [
                { id: 'id1', name: 'item1' },
                { id: 'id2', name: 'item2' },
                { id: 'id3', name: 'item3' },
            ]),
            repository,
            deletion,
        },
        global: {
            stubs: {
                'sw-data-grid-settings': true,
                'sw-context-button': true,
                'sw-context-menu-item': true,
                'sw-context-menu-divider': true,
                'sw-pagination': true,
                'sw-checkbox-field': true,
                'sw-data-grid-skeleton': true,
                'sw-bulk-edit-modal': true,
                'sw-data-grid-inline-edit': true,
                'router-link': true,
                'sw-button-group': true,
                'sw-provide': true,
            },
        },
    });
}

describe('src/app/component/entity/sw-entity-listing/deletion-host', () => {
    let repository;
    let deletion;
    let wrapper;

    beforeEach(async () => {
        repository = createRepository();
        deletion = useDeletionHost('test', { repository });
        wrapper = await createWrapper(repository, deletion);
        await wrapper.setData({
            selection: { id1: { id: 'id1' }, id2: { id: 'id2' }, id3: { id: 'id3' } },
            showBulkDeleteModal: true,
        });
    });

    /**
     * @characterization
     */
    it('deletes the selection through the host, refreshes and resets the selection', async () => {
        await wrapper.vm.deleteItems();

        expect(repository.syncDeleted).toHaveBeenCalledWith(['id1', 'id2', 'id3'], expect.anything());
        expect(repository.search).toHaveBeenCalled();
        expect(wrapper.vm.selection).toEqual({});
        expect(wrapper.vm.showBulkDeleteModal).toBe(false);
        expect(wrapper.emitted('items-delete-finish')).toHaveLength(1);
    });

    /**
     * @characterization
     */
    it('deletes only what a plugin left in the request', async () => {
        deletion.modify((request) => {
            request.ids = request.ids.filter((id) => id !== 'id2');
        });

        await wrapper.vm.deleteItems();

        expect(repository.syncDeleted).toHaveBeenCalledWith(['id1', 'id3'], expect.anything());
    });

    /**
     * @characterization
     */
    it('deletes a single row with one delete request', async () => {
        await wrapper.vm.deleteItem('id1');

        expect(repository.delete).toHaveBeenCalledWith('id1', expect.anything());
        expect(wrapper.emitted('delete-item-finish')).toEqual([['id1']]);
    });

    /**
     * @characterization
     */
    it('keeps the selection when a plugin asks for it', async () => {
        deletion.onSuccess(() => ({ keepSelection: true }));

        await wrapper.vm.deleteItems();

        expect(Object.keys(wrapper.vm.selection)).toEqual(['id1', 'id2', 'id3']);
    });

    /**
     * @characterization
     */
    it('closes the modal without deleting when a plugin stops the run', async () => {
        jest.spyOn(Shopware.Store.get('notification'), 'createNotification').mockReturnValue(null);
        deletion.onBefore((_request, { stop }) => stop({ errorMessage: 'Not allowed.' }));

        await wrapper.vm.deleteItems();

        expect(repository.syncDeleted).not.toHaveBeenCalled();
        expect(wrapper.vm.showBulkDeleteModal).toBe(false);
        expect(wrapper.vm.isBulkLoading).toBe(false);
        expect(wrapper.emitted('items-delete-finish')).toBeUndefined();
    });

    /**
     * @characterization
     */
    it('reports a failed deletion and still refreshes the listing', async () => {
        const error = new Error('constraint');
        repository.syncDeleted.mockRejectedValue(error);

        await wrapper.vm.deleteItems();

        expect(wrapper.emitted('delete-items-failed')).toEqual([
            [{ selectedIds: ['id1', 'id2', 'id3'], errorResponse: error }],
        ]);
        expect(repository.search).toHaveBeenCalled();
    });
});
