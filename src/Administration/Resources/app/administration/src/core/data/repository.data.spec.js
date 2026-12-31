/**
 * @sw-package framework
 */

import ChangesetGenerator from 'src/core/data/changeset-generator.data';
import RepositoryData from 'src/core/data/repository.data';
import IdCollection from 'test/_helper_/id.collection';
import Entity from 'src/core/data/entity.data';
import EntityCollection from 'src/core/data/entity-collection.data';
import Criteria from 'src/core/data/criteria.data';
import CacheService from 'src/app/service/cache.service';

const clientMock = global.repositoryFactoryMock.clientMock;
const responses = global.repositoryFactoryMock.responses;
const repositoryFactory = Shopware.Service('repositoryFactory');
const DEFAULT_CURRENCY = 'b7d2554b0ce847cd82f3ac9bd1c0dfca';

function mockContext() {
    return {
        apiPath: 'http://shopware.local/api',
        apiResourcePath: 'http://shopware.local/api/v2',
        assetsPath: 'http://shopware.local/bundles/',
        basePath: '',
        host: 'shopware.local',
        inheritance: false,
        installationPath: 'http://shopware.local',
        languageId: '2fbb5fe2e29a4d70aa5854ce7ce3e20b',
        currencyId: '7924299acc9641bfb8237a06e5aa0fa4',
        liveVersionId: '0fa91ce3e96a4bc2be4bd9ce752c3425',
        pathInfo: '/admin',
        port: 80,
        scheme: 'http',
        schemeAndHttpHost: 'http://shopware.local',
        uri: 'http://shopware.local/admin',
        authToken: {
            access: 'BwP_OL47uNW6k8iQzChh6SxE31XaleO_l4unyLNmFco',
        },
        measurementLengthUnit: null,
        measurementWeightUnit: null,
    };
}

function createRepositoryData() {
    return new RepositoryData(undefined, undefined, undefined, undefined, undefined, undefined, undefined, {});
}

if (!Shopware.Service('cacheService')) {
    Shopware.Service().register('cacheService', () => new CacheService());
}

describe('repository.data.ts', () => {
    const originalFetch = global.fetch;
    const originalBaseUrl = global.repositoryFactoryMock.httpClient.defaults.baseURL;

    beforeEach(async () => {
        clientMock.resetHistory();
        Shopware.Service('cacheService').clear();
    });

    afterEach(() => {
        global.fetch = originalFetch;
        global.repositoryFactoryMock.httpClient.defaults.baseURL = originalBaseUrl;
    });

    it('should search with the criteria title', async () => {
        responses.addResponse({
            method: 'POST',
            url: '/search/product',
            status: 200,
            response: {
                data: [],
            },
        });

        responses.addResponse({
            method: 'POST',
            url: '/search-ids/product',
            status: 200,
            response: {
                data: [],
            },
        });

        responses.addResponse({
            method: 'POST',
            url: '/search/product?title=ImmaTest',
            status: 200,
            response: {
                data: [],
            },
        });

        responses.addResponse({
            method: 'POST',
            url: '/search-ids/product?title=ImmaTest',
            status: 200,
            response: {
                data: [],
            },
        });

        const repository = repositoryFactory.create('product');

        const criteriaWithoutTitle = new Criteria();
        const criteriaWithTitle = new Criteria();
        criteriaWithTitle.setTitle('ImmaTest');

        repository.search(criteriaWithoutTitle);
        repository.searchIds(criteriaWithoutTitle);

        expect(clientMock.history.post[0].url).toBe('/search/product');
        expect(clientMock.history.post[1].url).toBe('/search-ids/product');

        repository.search(criteriaWithTitle);
        repository.searchIds(criteriaWithTitle);

        expect(clientMock.history.post[2].url).toBe('/search/product?title=ImmaTest');
        expect(clientMock.history.post[3].url).toBe('/search-ids/product?title=ImmaTest');
    });

    it('should iterate ids without requesting a total count', async () => {
        responses.addResponse({
            method: 'POST',
            url: '/search-ids/product',
            status: 200,
            response: {
                total: 1,
                data: ['product-id'],
            },
        });

        const repository = repositoryFactory.create('product');
        const criteria = new Criteria(1, 2);
        const callback = jest.fn(() => Promise.resolve());

        await repository.iterateIds(criteria, callback);

        expect(callback).toHaveBeenCalledWith(['product-id']);
        expect(clientMock.history.post).toHaveLength(1);
        expect(JSON.parse(clientMock.history.post[0].data)).toEqual(
            expect.objectContaining({
                limit: 2,
                'total-count-mode': 0,
            }),
        );
    });

    it('should build the correct headers', async () => {
        const repositoryData = createRepositoryData('language');
        const actualHeaders = repositoryData.buildHeaders(mockContext());
        const exptectedHeaders = {
            'sw-language-id': '2fbb5fe2e29a4d70aa5854ce7ce3e20b',
            Accept: 'application/vnd.api+json',
            Authorization: 'Bearer BwP_OL47uNW6k8iQzChh6SxE31XaleO_l4unyLNmFco',
            'Content-Type': 'application/json',
            'sw-api-compatibility': true,
            'sw-currency-id': '7924299acc9641bfb8237a06e5aa0fa4',
        };

        expect(actualHeaders).toEqual(exptectedHeaders);
    });

    it('should delete a version with a keepalive request', async () => {
        global.fetch = jest.fn(() => Promise.resolve());
        const repository = repositoryFactory.create('order');
        repository.httpClient.defaults.baseURL = 'http://shopware.local/api';

        await repository.deleteVersionWithKeepalive('order-id', 'version-id', mockContext());

        expect(global.fetch).toHaveBeenCalledWith('http://shopware.local/api/_action/version/version-id/order/order-id', {
            method: 'POST',
            headers: {
                Accept: 'application/vnd.api+json',
                Authorization: 'Bearer BwP_OL47uNW6k8iQzChh6SxE31XaleO_l4unyLNmFco',
                'Content-Type': 'application/json',
                'sw-api-compatibility': 'true',
                'sw-currency-id': '7924299acc9641bfb8237a06e5aa0fa4',
                'sw-language-id': '2fbb5fe2e29a4d70aa5854ce7ce3e20b',
            },
            body: '{}',
            keepalive: true,
        });
    });

    it('should fall back to the HTTP client when fetch is unavailable', async () => {
        global.fetch = undefined;
        const repository = repositoryFactory.create('order');
        responses.addResponse({
            method: 'POST',
            url: '/_action/version/version-id/order/order-id',
            status: 200,
            response: {},
        });

        await repository.deleteVersionWithKeepalive('order-id', 'version-id', mockContext());

        expect(clientMock.history.post).toHaveLength(1);
        expect(clientMock.history.post[0].url).toBe('/_action/version/version-id/order/order-id');
    });

    it('should include measurement units in headers', async () => {
        const repositoryData = createRepositoryData('language');
        const context = {
            ...mockContext(),
            measurementLengthUnit: 'cm',
            measurementWeightUnit: 'kg',
        };
        const actualHeaders = repositoryData.buildHeaders(context);

        expect(actualHeaders['sw-measurement-length-unit']).toBe('cm');
        expect(actualHeaders['sw-measurement-weight-unit']).toBe('kg');
    });

    it('should pass repository reads through the cache service when cache options are provided', async () => {
        responses.addResponse({
            method: 'POST',
            url: '/search/product',
            status: 200,
            response: {
                data: [],
            },
        });

        const cacheService = Shopware.Service('cacheService');
        const querySpy = jest.spyOn(cacheService, 'query');
        const repository = repositoryFactory.create('product');

        await repository.search(new Criteria(), {
            cacheKey: ['products'],
        });

        expect(querySpy).toHaveBeenCalledWith(
            expect.objectContaining({
                key: ['products'],
                fn: expect.any(Function),
            }),
        );
        expect(clientMock.history.post).toHaveLength(1);
    });

    it('should create one delete operation for multiple deletes', async () => {
        const ids = new IdCollection();

        responses.addResponse({
            method: 'Post',
            url: '_action/sync',
            status: 200,
            response: {},
        });

        const repository = repositoryFactory.create('product', null, {
            useSync: true,
        });
        const context = Shopware.Context.api;
        const product = repository.create(context, ids.get('product'));

        product.name = 'test';
        product.productNumber = ids.get('product');
        product.stock = 10;
        product.price = [{ currencyId: DEFAULT_CURRENCY, gross: 15, net: 10, linked: false }];
        product.tax = { name: 'test', taxRate: 15 };

        const categories = new EntityCollection(
            product.categories.source,
            product.categories.entity,
            product.categories.context,
            product.categories.criteria,
        );

        let factory = repositoryFactory.create('category');
        categories.add(factory.create(context, ids.get('cat-1')));
        categories.add(factory.create(context, ids.get('cat-2')));
        categories.add(factory.create(context, ids.get('cat-3')));

        const properties = new EntityCollection(
            product.properties.source,
            product.properties.entity,
            product.properties.context,
            product.properties.criteria,
        );

        factory = repositoryFactory.create('property_group_option');
        properties.add(factory.create(context, ids.get('option-1')));
        properties.add(factory.create(context, ids.get('option-2')));
        properties.add(factory.create(context, ids.get('option-3')));

        product.getOrigin().properties = properties;
        product.getOrigin().categories = categories;

        const changesetGenerator = new ChangesetGenerator();
        const changes = changesetGenerator.generate(product);

        expect(changes.deletionQueue).toHaveLength(6);

        // send new product to the server
        await repository.save(product);

        // expect that one request get send
        expect(clientMock.history.post).toHaveLength(1);

        // check that request for the product creation was created correctly
        const request = clientMock.history.post[0];

        expect(request.url).toBe('_action/sync');
        // axios-mock-adapter stores custom header values as strings in request history.
        expect(request.headers['single-operation']).toBe('true');

        expect(request.data).toEqual(
            JSON.stringify([
                {
                    action: 'delete',
                    payload: [
                        {
                            productId: ids.get('product'),
                            optionId: ids.get('option-1'),
                        },
                        {
                            productId: ids.get('product'),
                            optionId: ids.get('option-2'),
                        },
                        {
                            productId: ids.get('product'),
                            optionId: ids.get('option-3'),
                        },
                    ],
                    entity: 'product_property',
                },
                {
                    action: 'delete',
                    payload: [
                        {
                            productId: ids.get('product'),
                            categoryId: ids.get('cat-1'),
                        },
                        {
                            productId: ids.get('product'),
                            categoryId: ids.get('cat-2'),
                        },
                        {
                            productId: ids.get('product'),
                            categoryId: ids.get('cat-3'),
                        },
                    ],
                    entity: 'product_category',
                },
                {
                    key: 'write',
                    action: 'upsert',
                    entity: 'product',
                    payload: [
                        {
                            id: ids.get('product'),
                            price: [
                                {
                                    currencyId: DEFAULT_CURRENCY,
                                    gross: 15,
                                    net: 10,
                                    linked: false,
                                },
                            ],
                            productNumber: ids.get('product'),
                            stock: 10,
                            name: 'test',
                        },
                    ],
                },
            ]),
        );
    });

    it('should throw an 400 error when httpClient post call fails with error without source property', async () => {
        const productRepository = repositoryFactory.create('product');
        const product = productRepository.create();
        product.name = 'Our amazing product';

        responses.filterResponses((response) => {
            return response.url !== '_action/sync';
        });

        responses.addResponse({
            method: 'POST',
            url: '_action/sync',
            status: 400,
            response: {
                errors: [
                    {
                        status: '400',
                        code: 'CONTENT__DUPLICATE_PRODUCT_NUMBER',
                        title: 'Bad Request',
                        detail: 'Product with number "SW10000" already exists.',
                        meta: {
                            parameters: {
                                number: 'SW10000',
                            },
                        },
                    },
                ],
            },
        });

        let thrownError;

        try {
            await productRepository.saveWithSync(product);
        } catch (e) {
            thrownError = e;
        }

        expect(thrownError.message).toBe('Request failed with status code 400');
    });

    describe('api errors on delete', () => {
        const oldId = 'a5a4cd8fa3434cc6a8e2a7b7a9d0b3a1';
        const newId = 'b1f6a8d2c4e94d7f9a3b5c7d9e1f2a3b';

        beforeEach(() => {
            Shopware.Store.get('error').resetApiErrors();
            Shopware.Store.get('error').addApiError({
                expression: `tax.${oldId}`,
                error: { code: 'FRAMEWORK__DELETE_RESTRICTED' },
            });
        });

        /**
         * A failed delete's error banner stayed after a later successful delete.
         * @regression
         * @see https://github.com/shopware/shopware/pull/21781
         */
        describe('api errors after a successful delete', () => {
            /** @regression */
            it('should clear old api errors when a delete succeeds', async () => {
                responses.addResponse({ method: 'DELETE', url: `/tax/${newId}`, status: 204, response: {} });

                await repositoryFactory.create('tax').delete(newId);

                expect(Shopware.Store.get('error').api).toEqual({});
            });

            /** @regression */
            it('should clear old api errors when a sync delete succeeds', async () => {
                responses.addResponse({ method: 'POST', url: '_action/sync', status: 200, response: { success: true } });

                await repositoryFactory.create('tax').syncDeleted([newId]);

                expect(Shopware.Store.get('error').api).toEqual({});
            });
        });

        /** @characterization */
        it('should reject with the API error and store it when saving deletes an association', async () => {
            const error = { code: 'FRAMEWORK__DELETE_RESTRICTED', detail: 'Still in use' };
            const route = '/order/order-id/line-items';
            responses.addResponse({
                method: 'DELETE',
                url: `${route}/${newId}`,
                status: 400,
                response: { errors: [error] },
            });

            const order = new Entity('order-id', 'order', {
                extensions: {},
                lineItems: new EntityCollection(route, 'order_line_item', null, null, [{ id: newId }]),
            });
            order.lineItems.remove(newId);

            await expect(repositoryFactory.create('order').save(order)).rejects.toMatchObject({
                response: { data: { errors: [error] } },
            });
            expect(Shopware.Store.get('error').getErrorsForEntity('order_line_item', newId)).toMatchObject(error);
        });

        it('should keep old api errors on delete when keepApiErrors is set', async () => {
            responses.addResponse({ method: 'DELETE', url: `/tax/${newId}`, status: 204, response: {} });

            await repositoryFactory.create('tax', null, { keepApiErrors: true }).delete(newId);

            expect(Shopware.Store.get('error').getErrorsForEntity('tax', oldId)).toMatchObject({
                code: 'FRAMEWORK__DELETE_RESTRICTED',
            });
        });

        it('should keep old api errors on sync delete when keepApiErrors is set', async () => {
            responses.addResponse({ method: 'POST', url: '_action/sync', status: 200, response: { success: true } });

            await repositoryFactory.create('tax', null, { keepApiErrors: true }).syncDeleted([newId]);

            expect(Shopware.Store.get('error').getErrorsForEntity('tax', oldId)).toMatchObject({
                code: 'FRAMEWORK__DELETE_RESTRICTED',
            });
        });

        it('should reject syncDeleted when the error response has no sync result', async () => {
            responses.addResponse({
                method: 'POST',
                url: '_action/sync',
                status: 502,
                response: '<html>502 Bad Gateway</html>',
            });

            await expect(repositoryFactory.create('tax').syncDeleted([newId])).rejects.toMatchObject({
                response: { status: 502 },
            });
        });

        it('should reject delete with the original error response when there is no JSON errors list', async () => {
            responses.addResponse({
                method: 'DELETE',
                url: `/tax/${newId}`,
                status: 502,
                response: '<html>502 Bad Gateway</html>',
            });

            await expect(repositoryFactory.create('tax').delete(newId)).rejects.toMatchObject({
                response: { status: 502 },
            });
        });
    });

    describe('sendChanges error handling', () => {
        it('should reject when creating an entity fails without a JSON errors list', async () => {
            const repository = repositoryFactory.create('category');
            const category = repository.create();
            category.name = 'Broken connection category';

            responses.addResponse({
                method: 'POST',
                url: '/category',
                status: 502,
                response: '<html>502 Bad Gateway</html>',
            });

            await expect(repository.save(category)).rejects.toMatchObject({
                response: { status: 502 },
            });
        });

        it('should reject when updating an entity fails without a JSON errors list', async () => {
            const categoryId = 'a5a4cd8fa3434cc6a8e2a7b7a9d0b3a1';
            const repository = repositoryFactory.create('category');
            const category = new Entity(categoryId, 'category', {
                name: 'Original name',
            });
            category.name = 'Updated name';

            responses.addResponse({
                method: 'PATCH',
                url: `/category/${categoryId}`,
                status: 502,
                response: '<html>502 Bad Gateway</html>',
            });

            await expect(repository.save(category)).rejects.toMatchObject({
                response: { status: 502 },
            });
        });

        it('should still store API errors and reject when saving fails with an errors list', async () => {
            const categoryId = 'a5a4cd8fa3434cc6a8e2a7b7a9d0b3a2';
            const error = {
                code: 'c1051bb4-d103-4f74-8988-acbcafc7fdc3',
                detail: 'This value should not be blank.',
                source: { pointer: '/0/name' },
            };
            const repository = repositoryFactory.create('category');
            const category = new Entity(categoryId, 'category', {
                name: 'Original name',
            });
            category.name = '';

            responses.addResponse({
                method: 'PATCH',
                url: `/category/${categoryId}`,
                status: 400,
                response: { errors: [error] },
            });

            await expect(repository.save(category)).rejects.toMatchObject({
                response: { status: 400, data: { errors: [error] } },
            });
            expect(Shopware.Store.get('error').getApiError(category, 'name')).toMatchObject({
                code: error.code,
                detail: error.detail,
            });
        });
    });
});
