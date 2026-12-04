<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\System\SalesChannel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\RoutingException;
use Shopware\Core\Framework\ShopwareHttpException;
use Shopware\Core\System\SalesChannel\SalesChannelException;
use Shopware\Core\Test\Annotation\DisabledFeatures;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('discovery')]
#[CoversClass(SalesChannelException::class)]
class SalesChannelExceptionTest extends TestCase
{
    public function testMcpToolResultNotFoundMatchesTheAdminApiServer(): void
    {
        $e = SalesChannelException::mcpToolResultNotFound('abc');

        static::assertSame('Tool result "abc" not found. It may have expired or been stored by another caller.', $e->uri);
    }

    public function testMaintenancePasswordInvalidLength(): void
    {
        $e = SalesChannelException::maintenancePasswordInvalidLength();

        static::assertSame(Response::HTTP_BAD_REQUEST, $e->getStatusCode());
        static::assertSame(SalesChannelException::MAINTENANCE_PASSWORD_INVALID_LENGTH, $e->getErrorCode());
        static::assertSame('Maintenance password must be empty to disable it or contain at least 12 characters and at most 72 bytes.', $e->getMessage());
    }

    public function testMaintenancePasswordInvalid(): void
    {
        $e = SalesChannelException::maintenancePasswordInvalid();

        static::assertSame(Response::HTTP_UNAUTHORIZED, $e->getStatusCode());
        static::assertSame(SalesChannelException::MAINTENANCE_PASSWORD_INVALID, $e->getErrorCode());
        static::assertSame('The maintenance password is invalid.', $e->getMessage());
    }

    public function testMaintenancePasswordInvalidSource(): void
    {
        $e = SalesChannelException::maintenancePasswordInvalidSource();

        static::assertSame(Response::HTTP_FORBIDDEN, $e->getStatusCode());
        static::assertSame(SalesChannelException::MAINTENANCE_PASSWORD_INVALID_SOURCE, $e->getErrorCode());
        static::assertSame('Only Admin API requests may change a sales channel maintenance password.', $e->getMessage());
    }

    #[DataProvider('exceptionDataProvider')]
    public function testExceptions(ShopwareHttpException|SalesChannelException $exception, int $statusCode, string $errorCode, string $message): void
    {
        static::assertSame($statusCode, $exception->getStatusCode());
        static::assertSame($errorCode, $exception->getErrorCode());
        static::assertSame($message, $exception->getMessage());
    }

    /**
     * @return iterable<string, array{exception: ShopwareHttpException|SalesChannelException, statusCode: int, errorCode: string, message: string}>
     */
    public static function exceptionDataProvider(): iterable
    {
        yield SalesChannelException::CRITERIA_TOO_MANY_NESTED_CRITERIA => [
            'exception' => SalesChannelException::tooManyNestedCriteria(100),
            'statusCode' => Response::HTTP_BAD_REQUEST,
            'errorCode' => SalesChannelException::CRITERIA_TOO_MANY_NESTED_CRITERIA,
            'message' => 'The criteria contains more than 100 nested criteria.',
        ];

        yield SalesChannelException::SALES_CHANNEL_LANGUAGE_NOT_AVAILABLE_EXCEPTION => [
            'exception' => SalesChannelException::providedLanguageNotAvailable('myCustomScn', ['scn1', 'scn2']),
            'statusCode' => Response::HTTP_PRECONDITION_FAILED,
            'errorCode' => SalesChannelException::SALES_CHANNEL_LANGUAGE_NOT_AVAILABLE_EXCEPTION,
            'message' => 'Provided language "myCustomScn" is not in list of available languages: scn1, scn2',
        ];

        yield SalesChannelException::SALES_CHANNEL_DOES_NOT_EXISTS_EXCEPTION => [
            'exception' => SalesChannelException::salesChannelNotFound('myCustomScn'),
            'statusCode' => Response::HTTP_NOT_FOUND,
            'errorCode' => SalesChannelException::SALES_CHANNEL_DOES_NOT_EXISTS_EXCEPTION,
            'message' => 'Sales channel with id "myCustomScn" not found or not valid!.',
        ];

        yield MissingPrivilegeException::MISSING_PRIVILEGE_ERROR => [
            'exception' => SalesChannelException::missingPrivileges(['product_stream:read', 'category:read']),
            'statusCode' => Response::HTTP_FORBIDDEN,
            'errorCode' => MissingPrivilegeException::MISSING_PRIVILEGE_ERROR,
            'message' => '{"message":"Missing privilege","missingPrivileges":["product_stream:read","category:read"]}',
        ];

        yield SalesChannelException::LANGUAGE_INVALID_EXCEPTION => [
            'exception' => SalesChannelException::invalidLanguageId(),
            'statusCode' => Response::HTTP_PRECONDITION_FAILED,
            'errorCode' => SalesChannelException::LANGUAGE_INVALID_EXCEPTION,
            'message' => 'Provided language ID is not a valid UUID',
        ];

        yield SalesChannelException::NO_CONTEXT_DATA_EXCEPTION => [
            'exception' => SalesChannelException::noContextData('myCustomScn'),
            'statusCode' => Response::HTTP_PRECONDITION_FAILED,
            'errorCode' => SalesChannelException::NO_CONTEXT_DATA_EXCEPTION,
            'message' => 'No context data found for SalesChannel "myCustomScn"',
        ];

        yield SalesChannelException::COUNTRY_DOES_NOT_EXISTS_EXCEPTION => [
            'exception' => SalesChannelException::countryNotFound('myCustomCountry'),
            'statusCode' => Response::HTTP_NOT_FOUND,
            'errorCode' => SalesChannelException::COUNTRY_DOES_NOT_EXISTS_EXCEPTION,
            'message' => 'Could not find country with id "myCustomCountry"',
        ];

        yield SalesChannelException::COUNTRY_STATE_DOES_NOT_EXISTS_EXCEPTION => [
            'exception' => SalesChannelException::countryStateNotFound('myCustomCountryState'),
            'statusCode' => Response::HTTP_NOT_FOUND,
            'errorCode' => SalesChannelException::COUNTRY_STATE_DOES_NOT_EXISTS_EXCEPTION,
            'message' => 'Could not find country state with id "myCustomCountryState"',
        ];

        yield SalesChannelException::CURRENCY_DOES_NOT_EXISTS_EXCEPTION => [
            'exception' => SalesChannelException::currencyNotFound('myCustomCurrency'),
            'statusCode' => Response::HTTP_NOT_FOUND,
            'errorCode' => SalesChannelException::CURRENCY_DOES_NOT_EXISTS_EXCEPTION,
            'message' => 'Could not find currency with id "myCustomCurrency"',
        ];

        yield SalesChannelException::LANGUAGE_NOT_FOUND => [
            'exception' => SalesChannelException::languageNotFound('myCustomLanguage'),
            'statusCode' => Response::HTTP_PRECONDITION_FAILED,
            'errorCode' => SalesChannelException::LANGUAGE_NOT_FOUND,
            'message' => 'Could not find language with id "myCustomLanguage"',
        ];

        yield 'payment method not found exception' => [
            'exception' => SalesChannelException::unknownPaymentMethod('myCustomPaymentMethod'),
            'statusCode' => Response::HTTP_BAD_REQUEST,
            'errorCode' => 'CHECKOUT__UNKNOWN_PAYMENT_METHOD',
            'message' => 'Could not find payment method with id "myCustomPaymentMethod"',
        ];

        yield SalesChannelException::CONTEXT_TOKEN_NOT_ACCESSIBLE => [
            'exception' => SalesChannelException::contextTokenNotAccessible(),
            'statusCode' => Response::HTTP_BAD_REQUEST,
            'errorCode' => SalesChannelException::CONTEXT_TOKEN_NOT_ACCESSIBLE,
            'message' => 'The context token is not accessible in Twig rendering context, as the token should never be leaked in HTML content.',
        ];
    }

    public function testWrongTypeInTheRequestIsAClientError(): void
    {
        $exception = SalesChannelException::invalidType('The includes must be of the type array, string given');

        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertSame(SalesChannelException::INVALID_TYPE, $exception->getErrorCode());
        static::assertSame('The includes must be of the type array, string given', $exception->getMessage());
    }

    public function testInvalidRequestParameter(): void
    {
        $exception = SalesChannelException::invalidRequestParameter('type');

        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertSame(SalesChannelException::INVALID_REQUEST_PARAMETER_CODE, $exception->getErrorCode());
        static::assertSame('The parameter "type" is invalid.', $exception->getMessage());
    }

    #[DisabledFeatures(['v6.8.0.0'])]
    public function testInvalidRequestParameterDeprecated(): void
    {
        $exception = SalesChannelException::invalidRequestParameter('type');

        static::assertSame(Response::HTTP_BAD_REQUEST, $exception->getStatusCode());
        static::assertSame(RoutingException::INVALID_REQUEST_PARAMETER_CODE, $exception->getErrorCode());
        static::assertSame('The parameter "type" is invalid.', $exception->getMessage());
    }
}
