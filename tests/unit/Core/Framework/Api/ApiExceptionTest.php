<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Api;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\ApiException;
use Shopware\Core\Framework\Api\Context\Exception\InvalidContextSourceException;
use Shopware\Core\Framework\Api\Exception\ExpectationFailedException;
use Shopware\Core\Framework\Api\Exception\InvalidSalesChannelIdException;
use Shopware\Core\Framework\Api\Exception\InvalidSyncOperationException;
use Shopware\Core\Framework\Api\Exception\InvalidVersionNameException;
use Shopware\Core\Framework\Api\Exception\LiveVersionDeleteException;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\Api\Exception\NoEntityClonedException;
use Shopware\Core\Framework\Api\Exception\ResourceNotFoundException;
use Shopware\Core\Framework\Api\OAuth\OAuthResource;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\MissingReverseAssociation;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\Exception\SalesChannelNotFoundException;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ApiException::class)]
class ApiExceptionTest extends TestCase
{
    public function testInvalidSyncCriteriaException(): void
    {
        $exception = ApiException::invalidSyncCriteriaException('operationKey');

        static::assertSame(ApiException::API_INVALID_SYNC_CRITERIA_EXCEPTION, $exception->getErrorCode());
        static::assertSame('Sync operation operationKey, with action "delete", requires a criteria with at least one filter and can only be applied for mapping entities', $exception->getMessage());
    }

    public function testInvalidSyncOperationException(): void
    {
        $exception = ApiException::invalidSyncOperationException('message');

        static::assertSame(ApiException::API_INVALID_SYNC_OPERATION_EXCEPTION, $exception->getErrorCode());
        static::assertSame('message', $exception->getMessage());
    }

    public function testAuthThrottled(): void
    {
        $previous = new \RuntimeException('limit exceeded');
        $exception = ApiException::authThrottled(30, $previous);

        static::assertSame(Response::HTTP_TOO_MANY_REQUESTS, $exception->getStatusCode());
        static::assertSame(ApiException::API_AUTH_THROTTLED, $exception->getErrorCode());
        static::assertSame('Auth throttled for 30 seconds.', $exception->getMessage());
        static::assertSame(['seconds' => 30], $exception->getParameters());
        static::assertSame($previous, $exception->getPrevious());
    }

    public function testResolverNotFoundException(): void
    {
        $exception = ApiException::resolverNotFoundException('name');

        static::assertSame(ApiException::API_RESOLVER_NOT_FOUND_EXCEPTION, $exception->getErrorCode());
        static::assertSame('Foreign key resolver for key name not found', $exception->getMessage());
    }

    public function testUnsupportedAssociation(): void
    {
        $exception = ApiException::unsupportedAssociation('name');

        static::assertSame(ApiException::API_UNSUPPORTED_ASSOCIATION_FIELD, $exception->getErrorCode());
        static::assertSame('Unsupported association for field name', $exception->getMessage());
    }

    public function testMissingPrivileges(): void
    {
        $exception = ApiException::missingPrivileges(['read', 'write']);

        static::assertInstanceOf(MissingPrivilegeException::class, $exception);
    }

    public function testMissingReverseAssociation(): void
    {
        $exception = ApiException::missingReverseAssociation('order', 'customer');

        static::assertInstanceOf(MissingReverseAssociation::class, $exception);
    }

    public function testUnsupportedMediaType(): void
    {
        $exception = ApiException::unsupportedMediaType('jpeg');

        static::assertInstanceOf(UnsupportedMediaTypeHttpException::class, $exception);
        static::assertSame('The Content-Type "jpeg" is unsupported.', $exception->getMessage());
    }

    public function testUnsupportedResponseMediaTypes(): void
    {
        $exception = ApiException::unsupportedResponseMediaTypes(['text/plain', 'application/xml']);

        static::assertSame(0, $exception->getCode());
        static::assertSame(Response::HTTP_UNSUPPORTED_MEDIA_TYPE, $exception->getStatusCode());
        static::assertSame('All provided media types are unsupported. (text/plain, application/xml)', $exception->getMessage());
    }

    public function testNotExistingRelation(): void
    {
        $exception = ApiException::notExistingRelation('demo');

        static::assertSame(ApiException::API_NOT_EXISTING_RELATION_EXCEPTION, $exception->getErrorCode());
        static::assertSame('Resource at path "demo" is not an existing relation.', $exception->getMessage());
    }

    public function testBadRequest(): void
    {
        $exception = ApiException::badRequest('Bad request');

        static::assertInstanceOf(BadRequestHttpException::class, $exception);
        static::assertSame('Bad request', $exception->getMessage());
    }

    public function testMethodNotAllowed(): void
    {
        $exception = ApiException::methodNotAllowed(['GET'], 'Get only');

        static::assertInstanceOf(MethodNotAllowedHttpException::class, $exception);
        static::assertSame('Get only', $exception->getMessage());
    }

    public function testUnauthorized(): void
    {
        $exception = ApiException::unauthorized('challenge', 'Message');

        static::assertInstanceOf(UnauthorizedHttpException::class, $exception);
        static::assertSame('Message', $exception->getMessage());
    }

    public function testNoEntityCloned(): void
    {
        $exception = ApiException::noEntityCloned('order', '1234');

        static::assertInstanceOf(NoEntityClonedException::class, $exception);
        static::assertSame('Could not clone entity order with id 1234.', $exception->getMessage());
    }

    public function testInvalidCloneOverwrite(): void
    {
        $exception = ApiException::invalidCloneOverwrite('media.0.media.path');

        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertSame(ApiException::API_INVALID_CLONE_OVERWRITE, $exception->getErrorCode());
        static::assertSame('The value of "media.0.media.path" is not allowed in clone overwrites.', $exception->getMessage());
    }

    public function testExpectationFailed(): void
    {
        $exception = ApiException::expectationFailed([]);

        static::assertInstanceOf(ExpectationFailedException::class, $exception);
        static::assertSame('API Expectations failed', $exception->getMessage());
    }

    public function testExpectationNotSupported(): void
    {
        $exception = ApiException::expectationNotSupported();

        static::assertSame(Response::HTTP_EXPECTATION_FAILED, $exception->getStatusCode());
        static::assertSame(ApiException::API_EXPECTATION_NOT_SUPPORTED, $exception->getErrorCode());
        static::assertSame(
            'The "sw-expect-packages" header is not supported on endpoints that do not require authentication. Send it with an authenticated Admin API request.',
            $exception->getMessage()
        );
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testInvalidSyncOperation(): void
    {
        $exception = ApiException::invalidSyncOperation('Message');

        static::assertInstanceOf(InvalidSyncOperationException::class, $exception);
        static::assertSame('Message', $exception->getMessage());
    }

    public function testInvalidSalesChannelId(): void
    {
        $exception = ApiException::invalidSalesChannelId('123');

        static::assertInstanceOf(InvalidSalesChannelIdException::class, $exception);
        static::assertSame('The provided salesChannelId "123" is invalid.', $exception->getMessage());
    }

    public function testInvalidVersionName(): void
    {
        $exception = ApiException::invalidVersionName();

        static::assertInstanceOf(InvalidVersionNameException::class, $exception);
    }

    public function testSalesChannelNotFound(): void
    {
        $exception = ApiException::salesChannelNotFound();

        static::assertInstanceOf(SalesChannelNotFoundException::class, $exception);
    }

    public function testDeleteLiveVersion(): void
    {
        $exception = ApiException::deleteLiveVersion();

        static::assertInstanceOf(LiveVersionDeleteException::class, $exception);
    }

    public function testResourceNotFound(): void
    {
        $exception = ApiException::resourceNotFound('order', []);

        static::assertInstanceOf(ResourceNotFoundException::class, $exception);
    }

    public function testUnsupportedOperation(): void
    {
        $exception = ApiException::unsupportedOperation('invalid_operation');

        static::assertSame(ApiException::API_UNSUPPORTED_OPERATION_EXCEPTION, $exception->getErrorCode());
        static::assertSame('Unsupported invalid_operation operation.', $exception->getMessage());
    }

    public function testInvalidVersionId(): void
    {
        $exception = ApiException::invalidVersionId('invalid_version_id');

        static::assertSame(ApiException::API_INVALID_VERSION_ID, $exception->getErrorCode());
        static::assertSame('versionId invalid_version_id is not a valid uuid.', $exception->getMessage());
    }

    public function testInvalidApiType(): void
    {
        $exception = ApiException::invalidApiType('invalid_type');

        static::assertSame(ApiException::API_TYPE_PARAMETER_INVALID, $exception->getErrorCode());
        static::assertSame('Parameter type invalid_type is invalid.', $exception->getMessage());
    }

    public function testAppIdParameterIsMissing(): void
    {
        $exception = ApiException::appIdParameterIsMissing();

        static::assertSame(ApiException::API_APP_ID_PARAMETER_IS_MISSING, $exception->getErrorCode());
        static::assertSame('Parameter "id" is missing.', $exception->getMessage());
    }

    public function testSalesChannelIdParameterIsMissing(): void
    {
        $exception = ApiException::salesChannelIdParameterIsMissing();

        static::assertSame(ApiException::API_SALES_CHANNEL_ID_PARAMETER_IS_MISSING, $exception->getErrorCode());
        static::assertSame('Parameter "salesChannelId" is missing.', $exception->getMessage());
    }

    public function testCustomerIdParameterIsMissing(): void
    {
        $exception = ApiException::customerIdParameterIsMissing();

        static::assertSame(ApiException::API_CUSTOMER_ID_PARAMETER_IS_MISSING, $exception->getErrorCode());
        static::assertSame('Parameter "customerId" is missing.', $exception->getMessage());
    }

    public function testShippingCostsParameterIsMissing(): void
    {
        $exception = ApiException::shippingCostsParameterIsMissing();

        static::assertSame(ApiException::API_SHIPPING_COSTS_PARAMETER_IS_MISSING, $exception->getErrorCode());
        static::assertSame('Parameter "shippingCosts" is missing.', $exception->getMessage());
    }

    public function testUnableGenerateBundle(): void
    {
        $exception = ApiException::unableGenerateBundle('bundleName');

        static::assertSame(ApiException::API_UNABLE_GENERATE_BUNDLE, $exception->getErrorCode());
        static::assertSame('Unable to generate bundle directory for bundle "bundleName".', $exception->getMessage());
    }

    public function testSchemaDefinitionNotReadable(): void
    {
        $exception = ApiException::schemaDefinitionNotReadable('file');

        static::assertSame(ApiException::API_SCHEMA_DEFINITION_NOT_READABLE, $exception->getErrorCode());
    }

    public function testInvalidSchemaDefinitions(): void
    {
        $exception = ApiException::invalidSchemaDefinitions('file', new \JsonException());

        static::assertSame(ApiException::API_INVALID_SCHEMA_DEFINITION_EXCEPTION, $exception->getErrorCode());
    }

    public function testInvalidAccessKey(): void
    {
        $exception = ApiException::invalidAccessKey();

        static::assertSame(ApiException::API_INVALID_ACCESS_KEY_EXCEPTION, $exception->getErrorCode());
    }

    public function testInvalidAccessKeyIdentifier(): void
    {
        $exception = ApiException::invalidAccessKeyIdentifier();

        static::assertSame(ApiException::API_INVALID_ACCESS_KEY_IDENTIFIER_EXCEPTION, $exception->getErrorCode());
    }

    public function testInvalidOAuthRedirectUri(): void
    {
        $previous = new \RuntimeException('Library validation failed');
        $exception = ApiException::invalidOAuthRedirectUri($previous);

        static::assertSame(ApiException::API_OAUTH_INVALID_REDIRECT_URI, $exception->getErrorCode());
        static::assertSame(400, $exception->getStatusCode());
        static::assertSame('Redirect URL is not registered for this application.', $exception->getMessage());
        static::assertSame($previous, $exception->getPrevious());
    }

    public function testInsecureOAuthRedirectUri(): void
    {
        $exception = ApiException::insecureOAuthRedirectUri();

        static::assertSame(ApiException::API_OAUTH_INSECURE_REDIRECT_URI, $exception->getErrorCode());
        static::assertSame(400, $exception->getStatusCode());
        static::assertSame('Redirect URL must use https. Plain http is only allowed for localhost and loopback IP addresses.', $exception->getMessage());
    }

    public function testSalesChannelInMaintenanceMode(): void
    {
        $exception = ApiException::salesChannelInMaintenanceMode();

        static::assertSame(ApiException::API_SALES_CHANNEL_MAINTENANCE_MODE, $exception->getErrorCode());
    }

    public function testAdminApiSourceExpected(): void
    {
        $exception = ApiException::invalidAdminSource('fooSource');

        static::assertSame(InvalidContextSourceException::class, $exception::class);
        static::assertSame(ApiException::API_INVALID_CONTEXT_SOURCE, $exception->getErrorCode());
    }

    public function testUserNotLoggedIn(): void
    {
        $exception = ApiException::userNotLoggedIn();

        static::assertSame(ApiException::class, $exception::class);
        static::assertSame(ApiException::API_EXPECTED_USER, $exception->getErrorCode());
    }

    public function testUnsupportedStoreApiSchemaEndpoint(): void
    {
        $exception = ApiException::unsupportedStoreApiSchemaEndpoint();

        static::assertSame(ApiException::API_UNSUPPORTED_STORE_API_SCHEMA_ENDPOINT, $exception->getErrorCode());
        static::assertSame(
            'The Store-API does not support the entity schema endpoint. Use `/store-api/_info/openapi3.json` for the OpenAPI specification.',
            $exception->getMessage()
        );
    }

    public function testCanNotResolveForeignKeysException(): void
    {
        $exception = ApiException::canNotResolveForeignKeysException([
            ['pointer' => '/0/taxId', 'entity' => 'tax'],
            ['pointer' => '/1/manufacturerId', 'entity' => 'product_manufacturer'],
        ]);

        static::assertSame(ApiException::API_INVALID_SYNC_RESOLVERS, $exception->getErrorCode());
        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertStringContainsString('Can not resolve foreign key at position /0/taxId. Reference field: tax', $exception->getMessage());
        static::assertStringContainsString('Can not resolve foreign key at position /1/manufacturerId. Reference field: product_manufacturer', $exception->getMessage());
        static::assertSame('/0/taxId', $exception->getParameter('pointer-0'));
        static::assertSame('product_manufacturer', $exception->getParameter('field-1'));
    }

    public function testApiDefinitionGeneratorNotFound(): void
    {
        $exception = ApiException::apiDefinitionGeneratorNotFound('foo');

        static::assertSame(ApiException::API_DEFINITION_GENERATOR_NOT_FOUND, $exception->getErrorCode());
        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertSame('Definition generator for format "foo" not found.', $exception->getMessage());
        static::assertSame('foo', $exception->getParameter('format'));
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testApiDefinitionGeneratorNotFoundDeprecated(): void
    {
        $exception = ApiException::apiDefinitionGeneratorNotFound('foo');

        static::assertSame('FRAMEWORK__API_DEFINITION_GENERATOR_NOT_SUPPORTED', $exception->getErrorCode());
        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertSame('A definition generator for format "foo" was not found.', $exception->getMessage());
        static::assertSame('foo', $exception->getParameter('format'));
    }

    public function testOauthInvalidTarget(): void
    {
        $exception = ApiException::oauthInvalidTarget('hint');

        static::assertSame('invalid_target', $exception->getErrorType());
        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getHttpStatusCode());
        static::assertSame(OAuthResource::ERROR_CODE_INVALID_TARGET, $exception->getCode());
        static::assertSame('hint', $exception->getHint());
    }

    public function testOauthTokenNotValidForResource(): void
    {
        $exception = ApiException::oauthTokenNotValidForResource();

        static::assertSame('invalid_token', $exception->getErrorType());
        static::assertSame(Response::HTTP_UNAUTHORIZED, $exception->getHttpStatusCode());
        static::assertSame(9, $exception->getCode());
    }
}
