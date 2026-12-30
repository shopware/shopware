/**
 * @sw-package fundamentals@framework
 */
import MockAdapter from 'axios-mock-adapter';
import { deprecations } from 'test/_helper_/deprecations';
import createHTTPClient from 'src/core/factory/http.factory';
import createLoginService from 'src/core/service/login.service';
import UserRecoveryApiService from './user-recovery.api.service';

const tokenPath = '/_action/user/user-recovery/token/check';
const passwordPath = '/_action/user/user-recovery/password';
const token = 'recovery-token';

function createService() {
    const client = createHTTPClient(Shopware.Context.api);
    const clientMock = new MockAdapter(client);
    const service = new UserRecoveryApiService(client, createLoginService(client, Shopware.Context.api));

    return { service, clientMock };
}

describe('UserRecoveryApiService.checkToken', () => {
    it('sends the token only in the POST body', async () => {
        const { service, clientMock } = createService();
        clientMock.onPost(tokenPath, { token }).reply(200);

        await service.checkToken(token);

        expect(clientMock.history.post).toHaveLength(1);
        expect(clientMock.history.post[0]?.params).toBeUndefined();
        expect(clientMock.history.get).toHaveLength(0);
    });

    it.each([400, 404, 429, 500])(
        'propagates a POST failure with status %i without sending the token again',
        async (status) => {
            const { service, clientMock } = createService();
            clientMock.onPost(tokenPath).reply(status);

            await expect(service.checkToken(token)).rejects.toMatchObject({ response: { status } });

            expect(clientMock.history.get).toHaveLength(0);
        },
    );

    // @deprecated tag:v6.8.0 - The test will be removed with the checkHash() alias.
    it.deprecated('v6.8.0.0')('is still reachable through the deprecated checkHash alias', async () => {
        const { service, clientMock } = createService();
        clientMock.onPost(tokenPath, { token }).reply(200);

        await service.checkHash(token);

        expect(clientMock.history.post).toHaveLength(1);
        expect(deprecations).toHaveTriggered('userRecoveryService.checkHash() is deprecated');
    });
});

describe('UserRecoveryApiService.updateUserPassword', () => {
    it('sends the token under the token key', async () => {
        const { service, clientMock } = createService();
        clientMock.onPatch(passwordPath, { token, password: 'new', passwordConfirm: 'new' }).reply(200);

        await service.updateUserPassword(token, 'new', 'new');

        expect(clientMock.history.patch).toHaveLength(1);
    });
});
