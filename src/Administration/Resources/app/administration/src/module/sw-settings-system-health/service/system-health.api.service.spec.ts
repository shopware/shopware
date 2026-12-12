/**
 * @sw-package framework
 */
import createLoginService from 'src/core/service/login.service';
import createHTTPClient from 'src/core/factory/http.factory';
import MockAdapter from 'axios-mock-adapter';
import SystemHealthApiService from './system-health.api.service';

function createService() {
    const context = Shopware.Context?.api || {};
    const client = createHTTPClient(context);
    const mock = new MockAdapter(client);
    const service = new SystemHealthApiService(client, createLoginService(client, context));

    return { service, mock };
}

const latest = {
    checks: [
        { name: 'AppUrlVerification', category: 'EXTERNAL', ttl: 3600 },
        { name: 'LocalesReadiness', category: 'FEATURE', ttl: 3600 },
    ],
    results: [
        {
            name: 'AppUrlVerification',
            status: 'OK',
            healthy: true,
            message: '',
            extra: {},
            checkedAt: '2026-11-24T10:00:00+00:00',
        },
    ],
};

const joined = [
    { ...latest.checks[0], result: latest.results[0] },
    { ...latest.checks[1], result: null },
];

describe('module/sw-settings-system-health/service/system-health.api.service', () => {
    it('should load the checks with their latest result', async () => {
        const { service, mock } = createService();
        mock.onGet('/_info/system-check/latest-results').reply(200, latest);

        expect(await service.getChecks()).toEqual(joined);
    });

    it('should load only the checks with the given names', async () => {
        const { service, mock } = createService();
        mock.onGet('/_info/system-check/latest-results').reply(200, latest);

        await service.getChecks(['AppUrlVerification']);

        expect(mock.history.get[0].params).toEqual({ checks: ['AppUrlVerification'] });
    });

    it('should queue all checks without names', async () => {
        const { service, mock } = createService();
        mock.onPost('/_action/system-check/run').reply(202);

        await service.run();

        expect(mock.history.post[0].data).toBeUndefined();
    });

    it('should queue the checks with the given names', async () => {
        const { service, mock } = createService();
        mock.onPost('/_action/system-check/run').reply(202);

        await service.run(['AppUrlVerification', 'ShopId']);

        expect(JSON.parse(mock.history.post[0].data as string)).toEqual({ checks: ['AppUrlVerification', 'ShopId'] });
    });
});
