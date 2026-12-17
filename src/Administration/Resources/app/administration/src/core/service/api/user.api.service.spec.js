/**
 * @sw-package fundamentals@framework
 */
import UserApiService from 'src/core/service/api/user.api.service';

describe('UserApiService MFA policy', () => {
    /** @characterization */
    it('reads requirements with the session token and saves boolean changes with the verified token', async () => {
        const rules = [{ scope: 'admin', name: '', enabled: false }];
        const updated = [{ scope: 'admin', name: '', enabled: true }];
        const client = {
            get: jest.fn().mockResolvedValue({ data: { rules } }),
            post: jest.fn().mockResolvedValue({ data: { rules: updated } }),
        };
        const service = new UserApiService(client, { getToken: () => 'session' });

        await expect(service.getMfaPolicy()).resolves.toEqual(rules);
        expect(client.get).toHaveBeenCalledWith('/_action/user/mfa-policy', {
            headers: expect.objectContaining({ Authorization: 'Bearer session' }),
        });

        const changes = [{ scope: 'admin', enabled: true }];
        await expect(service.saveMfaPolicy(changes, 'verified')).resolves.toEqual(updated);
        expect(client.post).toHaveBeenCalledWith(
            '/_action/user/mfa-policy',
            { rules: changes },
            {
                headers: expect.objectContaining({ Authorization: 'Bearer verified' }),
            },
        );
    });

    /** @characterization */
    it('propagates rejected policy changes to the settings page', async () => {
        const client = { post: jest.fn().mockRejectedValue(new Error('Verification required')) };
        const service = new UserApiService(client, { getToken: () => 'session' });

        await expect(service.saveMfaPolicy([{ scope: 'all', enabled: true }], 'expired')).rejects.toThrow(
            'Verification required',
        );
    });
});
