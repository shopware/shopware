import AppClientService from '../../src/service/app-client.service';

/**
 * @package storefront
 */
describe('App Client Service', () => {
    beforeEach(() => {
        window['router']['frontend.app-system.generate-token'] = 'http://localhost/Placeholder';
        window.sessionStorage.clear();
    });

    it('handles not customer logged in', async () => {
        global.fetch = jest.fn(() =>
            Promise.resolve({
                ok: false,
                status: 403,
                text: () => Promise.resolve('Error'),
            })
        );

        const appClientService = new AppClientService('test');

        await expect(appClientService.get('https://my-app-backend.com')).rejects.toThrow('Error while fetching token');
    });

    it('passes token to follow up', async () => {
        global.fetch = jest.fn()
            .mockReturnValueOnce(Promise.resolve({
                ok: true,
                json: () => Promise.resolve({
                    token: 'test-token',
                    shopId: 'foo',
                    expires: 0,
                }),
            }))
            .mockImplementationOnce((url, args) => {
                expect(url).toBe('https://my-app-backend.com');
                expect(args.headers['shopware-app-token']).toBe('test-token')
                expect(args.headers['shopware-app-shop-id']).toBe('foo');

                return Promise.resolve({
                    ok: true,
                });
            });

        const appClientService = new AppClientService('test');

        const resp = await appClientService.get('https://my-app-backend.com');
        expect(resp.ok).toBe(true);
    });

    it('token request gets cached', async () => {
        const expires = new Date();
        expires.setTime(expires.getTime() + 3000);

        global.fetch = jest.fn()
            .mockReturnValueOnce(Promise.resolve({
                ok: true,
                json: () => Promise.resolve({
                    token: 'test-token',
                    shopId: 'foo',
                    expires: expires.toISOString(),
                }),
            }))
            .mockImplementationOnce((url, args) => {
                expect(url).toBe('https://my-app-backend.com');
                expect(args.headers['shopware-app-token']).toBe('test-token')
                expect(args.headers['shopware-app-shop-id']).toBe('foo');

                return Promise.resolve({
                    ok: true,
                });
            })
            .mockImplementationOnce((url, args) => {
                expect(url).toBe('https://my-app-backend.com');
                expect(args.headers['shopware-app-token']).toBe('test-token')
                expect(args.headers['shopware-app-shop-id']).toBe('foo');

                return Promise.resolve({
                    ok: true,
                });
            });

        const appClientService = new AppClientService('test');

        const resp = await appClientService.get('https://my-app-backend.com');
        expect(resp.ok).toBe(true);

        // The second request should not trigger a token request, so we have 3
        const resp2 = await appClientService.get('https://my-app-backend.com');
        expect(resp2.ok).toBe(true);

        expect(global.fetch).toHaveBeenCalledTimes(3);
    });

    it('expired token gets again requested', async () => {
        global.fetch = jest.fn()
            .mockReturnValueOnce(Promise.resolve({
                ok: true,
                json: () => Promise.resolve({
                    token: 'test-token',
                    shopId: 'foo',
                    expires: 0,
                }),
            }))
            .mockReturnValueOnce(Promise.resolve({
                ok: true,
            }))
            .mockReturnValueOnce(Promise.resolve({
                ok: true,
                json: () => Promise.resolve({
                    token: 'test-token',
                    shopId: 'foo',
                    expires: 0,
                }),
            }))
            .mockReturnValueOnce(Promise.resolve({
                ok: true,
            }));

        const appClientService = new AppClientService('test');

        await appClientService.get('https://my-app-backend.com');
        await appClientService.patch('https://my-app-backend.com');

        expect(global.fetch).toHaveBeenCalledTimes(4);
    });

    it('reset', async () => {
        global.fetch = jest.fn()
            .mockReturnValueOnce(Promise.resolve({
                ok: true,
                json: () => Promise.resolve({
                    token: 'test-token',
                    shopId: 'foo',
                    expires: 0,
                }),
            }))
            .mockReturnValueOnce(Promise.resolve({
                ok: true,
            }));

        const appClientService = new AppClientService('test');

        await appClientService.get('https://my-app-backend.com');

        expect(window.sessionStorage.length).toBe(1);
        appClientService.reset();

        expect(window.sessionStorage.length).toBe(0);
    });

    it('test post', async () => {
        global.fetch = jest.fn()
            .mockReturnValueOnce(Promise.resolve({
                ok: true,
                json: () => Promise.resolve({
                    token: 'test-token',
                    shopId: 'foo',
                    expires: 0,
                }),
            }))
            .mockImplementation((url, args) => {
                expect(args.method).toBe('POST');

                return Promise.resolve({
                    ok: true,
                });
            });

        const appClientService = new AppClientService('test');

        const resp = await appClientService.post('https://my-app-backend.com');
        expect(resp.ok).toBe(true);
        expect(global.fetch).toHaveBeenCalledTimes(2);
    });

    describe('in a test session', () => {
        const tokenResponse = (token, expires) => Promise.resolve({
            ok: true,
            json: () => Promise.resolve({
                token,
                shopId: 'foo',
                expires,
            }),
        });

        afterEach(() => {
            document.cookie = 'sw-test-session=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/';
        });

        it('caches the token of a test session under its own key', async () => {
            document.cookie = 'sw-test-session=1; path=/';

            global.fetch = jest.fn()
                .mockReturnValueOnce(tokenResponse('test-session-token', 0))
                .mockReturnValueOnce(Promise.resolve({
                    ok: true,
                }));

            await new AppClientService('test').get('https://my-app-backend.com');

            expect(JSON.parse(window.sessionStorage.getItem('app-system.test.test-session')).headers['shopware-app-token']).toBe('test-session-token');
            expect(window.sessionStorage.getItem('app-system.test')).toBeNull();
        });

        it('fetches a token that matches when a test session starts or ends', async () => {
            const expires = new Date(Date.now() + 60000).toISOString();

            global.fetch = jest.fn()
                .mockReturnValueOnce(tokenResponse('live-token', expires))
                .mockReturnValueOnce(Promise.resolve({ ok: true }))
                .mockReturnValueOnce(tokenResponse('test-session-token', expires))
                .mockReturnValueOnce(Promise.resolve({ ok: true }))
                .mockReturnValueOnce(Promise.resolve({ ok: true }));

            const appClientService = new AppClientService('test');

            await appClientService.get('https://my-app-backend.com');

            document.cookie = 'sw-test-session=1; path=/';
            await appClientService.get('https://my-app-backend.com');

            document.cookie = 'sw-test-session=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/';
            await appClientService.get('https://my-app-backend.com');

            // one token request per session; after the test session, the cached live token is used again
            expect(global.fetch).toHaveBeenCalledTimes(5);
            expect(global.fetch.mock.calls[1][1].headers['shopware-app-token']).toBe('live-token');
            expect(global.fetch.mock.calls[3][1].headers['shopware-app-token']).toBe('test-session-token');
            expect(global.fetch.mock.calls[4][1].headers['shopware-app-token']).toBe('live-token');
        });

        it('drops the live token too when it is reset', async () => {
            window.sessionStorage.setItem('app-system.test', 'live');
            window.sessionStorage.setItem('app-system.test.test-session', 'test');

            document.cookie = 'sw-test-session=1; path=/';
            new AppClientService('test').reset();

            expect(window.sessionStorage.length).toBe(0);
        });

        it('caches the token under the key of the session it was issued for', async () => {
            const expires = new Date(Date.now() + 60000).toISOString();

            global.fetch = jest.fn()
                .mockImplementationOnce(() => {
                    // a marked session without the cookie gets it back with the token
                    document.cookie = 'sw-test-session=1; path=/';

                    return tokenResponse('test-session-token', expires);
                })
                .mockReturnValueOnce(Promise.resolve({ ok: true }))
                .mockReturnValueOnce(Promise.resolve({ ok: true }));

            const appClientService = new AppClientService('test');

            await appClientService.get('https://my-app-backend.com');
            await appClientService.get('https://my-app-backend.com');

            expect(window.sessionStorage.getItem('app-system.test')).toBeNull();
            expect(global.fetch).toHaveBeenCalledTimes(3);
            expect(global.fetch.mock.calls[2][1].headers['shopware-app-token']).toBe('test-session-token');
        });
    });

    it('test delete', async () => {
        global.fetch = jest.fn()
            .mockReturnValueOnce(Promise.resolve({
                ok: true,
                json: () => Promise.resolve({
                    token: 'test-token',
                    shopId: 'foo',
                    expires: 0,
                }),
            }))
            .mockImplementation((url, args) => {
                expect(args.method).toBe('DELETE');

                return Promise.resolve({
                    ok: true,
                });
            });

        const appClientService = new AppClientService('test');

        const resp = await appClientService.delete('https://my-app-backend.com');
        expect(resp.ok).toBe(true);
        expect(global.fetch).toHaveBeenCalledTimes(2);
    });
})
