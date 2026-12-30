/**
 * @sw-package discovery
 */

import MockAdapter from 'axios-mock-adapter';
import createHttpClient from 'src/core/factory/http.factory';
import UserConfigService from 'src/core/service/api/user-config.api.service';
import createLoginService from 'src/core/service/login.service';
import SalesChannelFavoritesService from 'src/module/sw-sales-channel/service/sales-channel-favorites.service';

const responses = global.repositoryFactoryMock.responses;

responses.addResponse({
    method: 'Post',
    url: '/search/user-config',
    status: 200,
    response: {
        data: [
            {
                id: '8badf7ebe678ab968fe88c269c214ea6',
                userId: '8fe88c269c214ea68badf7ebe678ab96',
                key: SalesChannelFavoritesService.USER_CONFIG_KEY,
                value: [],
            },
        ],
    },
});

responses.addResponse({
    method: 'Post',
    url: '/user-config',
    status: 200,
    response: {
        data: [],
    },
});

describe('module/sw-sales-channel/service/sales-channel-favorites.service.spec.js', () => {
    let service;

    beforeEach(async () => {
        Shopware.Store.get('session').setCurrentUser({
            id: '8fe88c269c214ea68badf7ebe678ab96',
        });

        service = new SalesChannelFavoritesService();
    });

    it('getFavoriteIds > should return favorites from internal state', async () => {
        const expected = ['foo', 'bar'];
        service.state.favorites = expected;

        expect(service.getFavoriteIds()).toEqual(expected);
    });

    it('isFavorite > checks if given string is included in favorites', async () => {
        const expected = 'bar';
        service.state.favorites = ['foo', 'bar'];

        expect(service.isFavorite(expected)).toBeTruthy();
    });

    it('update > pushes new item to favorites and calls "saveUserConfig"', async () => {
        const newItem = 'biz';

        service.saveUserConfig = jest.fn();
        service.state.favorites = ['foo', 'bar'];

        service.update(true, newItem);

        expect(service.isFavorite(newItem)).toBeTruthy();
        expect(service.saveUserConfig).toHaveBeenCalled();
    });

    it('update > removes existing item from favorites and calls "saveUserConfig"', async () => {
        const removedItem = 'bar';

        service.saveUserConfig = jest.fn();
        service.state.favorites = ['foo', 'bar'];

        service.update(false, removedItem);

        expect(service.isFavorite(removedItem)).toBeFalsy();
        expect(service.saveUserConfig).toHaveBeenCalled();
    });

    it('update > does not add or remove items with a wrong state', async () => {
        const existingItem = 'foo';
        const nonExistingItem = 'biz';

        service.state.favorites = ['foo', 'bar'];

        service.update(false, nonExistingItem);
        expect(service.isFavorite(nonExistingItem)).toBeFalsy();

        service.update(true, existingItem);
        expect(service.isFavorite(existingItem)).toBeTruthy();
    });

    it('createUserConfigEntity > entity has specific values', async () => {
        const expectedValues = {
            userId: Shopware.Store.get('session').currentUser.id,
            key: SalesChannelFavoritesService.USER_CONFIG_KEY,
            value: [],
        };

        const entity = service.createUserConfigEntity(SalesChannelFavoritesService.USER_CONFIG_KEY);

        expect(entity).toMatchObject(expectedValues);
    });

    it('handleEmptyUserConfig > replaces the property "value" with an empty array', async () => {
        const userConfigMock = {
            value: {},
        };

        service.handleEmptyUserConfig(userConfigMock);

        expect(Array.isArray(userConfigMock.value)).toBeTruthy();
    });

    it('getCurrentUserId > returns the userId of the current session user', async () => {
        expect(service.getCurrentUserId()).toBe('8fe88c269c214ea68badf7ebe678ab96');
    });

    /** @characterization */
    it('update > keeps the stored favorites when a forced reload of the user config fails', async () => {
        global.activeAclRoles = ['user_config:read', 'user_config:create', 'user_config:update'];
        const client = createHttpClient();
        const mockAdapter = new MockAdapter(client);
        const userConfigService = new UserConfigService(client, createLoginService(client, Shopware.Context.api));
        const { search, upsert } = Shopware.Service('userConfigService');
        search.mockImplementation((keys, forceReload) => userConfigService.search(keys, forceReload));
        upsert.mockImplementation((data) => userConfigService.upsert(data));
        jest.spyOn(Shopware.Utils.debug, 'error').mockImplementation();

        const answers = [];
        mockAdapter.onGet('/api/_info/config-me').reply(() => new Promise((resolve) => answers.push(resolve)));
        mockAdapter.onPatch('/api/_info/config-me').reply(204);

        service.refresh();
        await flushPromises();
        void userConfigService.search(['core.otherConfig'], true);
        await flushPromises();

        const [answerRefresh, answerReload] = answers;
        answerRefresh([200, { data: { [SalesChannelFavoritesService.USER_CONFIG_KEY]: ['foo'] } }]);
        await flushPromises();
        answerReload([500]);
        await flushPromises();
        void service.update(true, 'bar');
        await flushPromises();

        expect(JSON.parse(mockAdapter.history.patch[0].data)).toEqual({
            [SalesChannelFavoritesService.USER_CONFIG_KEY]: ['foo', 'bar'],
        });
    });
});
