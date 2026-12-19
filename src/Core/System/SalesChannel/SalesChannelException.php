<?php declare(strict_types=1);

namespace Shopware\Core\System\SalesChannel;

use Mcp\Exception\ResourceNotFoundException;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Customer\Exception\CustomerNotFoundByIdException;
use Shopware\Core\Checkout\Order\OrderException;
use Shopware\Core\Checkout\Payment\PaymentException;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\RestrictDeleteViolationException;
use Shopware\Core\Framework\Deprecation\BCChange\ReturnTypeNarrowing;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\McpException;
use Shopware\Core\Framework\Routing\RoutingException;
use Shopware\Core\Framework\ShopwareHttpException;
use Shopware\Core\System\SalesChannel\Exception\NoContextDataException;
use Symfony\Component\HttpFoundation\Response;

#[Package('discovery')]
class SalesChannelException extends HttpException
{
    final public const SALES_CHANNEL_DOES_NOT_EXISTS_EXCEPTION = 'SYSTEM__SALES_CHANNEL_DOES_NOT_EXISTS';
    final public const LANGUAGE_INVALID_EXCEPTION = 'SYSTEM__LANGUAGE_INVALID_EXCEPTION';
    final public const COUNTRY_DOES_NOT_EXISTS_EXCEPTION = 'SYSTEM__COUNTRY_DOES_NOT_EXISTS_EXCEPTION';
    final public const CURRENCY_DOES_NOT_EXISTS_EXCEPTION = 'SYSTEM__CURRENCY_DOES_NOT_EXISTS_EXCEPTION';
    final public const COUNTRY_STATE_DOES_NOT_EXISTS_EXCEPTION = 'SYSTEM__COUNTRY_STATE_DOES_NOT_EXISTS_EXCEPTION';
    final public const TAX_DOES_NOT_EXISTS_EXCEPTION = 'SYSTEM__TAX_DOES_NOT_EXISTS_EXCEPTION';
    final public const CUSTOMER_GROUP_DOES_NOT_EXISTS_EXCEPTION = 'SYSTEM__CUSTOMER_GROUP_DOES_NOT_EXISTS_EXCEPTION';
    final public const SHIPPING_METHOD_DOES_NOT_EXISTS_EXCEPTION = 'SYSTEM__SHIPPING_METHOD_DOES_NOT_EXISTS_EXCEPTION';
    final public const SALES_CHANNEL_LANGUAGE_NOT_AVAILABLE_EXCEPTION = 'SYSTEM__SALES_CHANNEL_LANGUAGE_NOT_AVAILABLE_EXCEPTION';
    final public const NO_CONTEXT_DATA_EXCEPTION = 'SYSTEM__NO_CONTEXT_DATA_EXCEPTION';
    final public const LANGUAGE_NOT_FOUND = 'SYSTEM__LANGUAGE_NOT_FOUND';
    final public const SALES_CHANNEL_DOMAIN_IN_USE = 'SYSTEM__SALES_CHANNEL_DOMAIN_IN_USE';
    final public const CRITERIA_TOO_MANY_NESTED_CRITERIA = 'SYSTEM__CRITERIA_TOO_MANY_NESTED_CRITERIA';
    final public const INVALID_TYPE = 'FRAMEWORK__INVALID_TYPE';
    final public const CURRENCY_INVALID_EXCEPTION = 'SYSTEM__CURRENCY_INVALID_EXCEPTION';
    final public const COUNTRY_INVALID_EXCEPTION = 'SYSTEM__COUNTRY_INVALID_EXCEPTION';
    final public const COUNTRY_STATE_INVALID_EXCEPTION = 'SYSTEM__COUNTRY_STATE_INVALID_EXCEPTION';
    final public const SALES_CHANNEL_CONTEXT_PERMISSIONS_LOCKED = 'SYSTEM__SALES_CHANNEL_CONTEXT_PERMISSIONS_LOCKED';
    final public const ENCODING_INVALID_STRUCT_EXCEPTION = 'SYSTEM__ENCODING_INVALID_STRUCT_EXCEPTION';
    final public const ENCODING_MISSING_AGGREGATION_EXCEPTION = 'SYSTEM__ENCODING_MISSING_AGGREGATION_EXCEPTION';
    final public const ORDER_NOT_FOUND_CODE = 'SYSTEM__ORDER_NOT_FOUND_CODE';
    final public const MISSING_ORDER_ASSOCIATION_CODE = 'SYSTEM__MISSING_ORDER_ASSOCIATION_CODE';
    final public const CONTEXT_TOKEN_NOT_ACCESSIBLE = 'SYSTEM__CONTEXT_TOKEN_NOT_ACCESSIBLE';
    final public const SALES_CHANNEL_MAPPING_INVALID_OPERATION = 'SYSTEM__SALES_CHANNEL_MAPPING_INVALID_OPERATION';
    final public const SALES_CHANNEL_FILE_INVALID_PATH = 'FRAMEWORK__SALES_CHANNEL_FILE_INVALID_PATH';
    final public const SALES_CHANNEL_FILE_INVALID_FILE_FAMILY = 'FRAMEWORK__SALES_CHANNEL_FILE_INVALID_FILE_FAMILY';
    final public const SALES_CHANNEL_FILE_MISSING_FILE_NAME = 'FRAMEWORK__SALES_CHANNEL_FILE_MISSING_FILE_NAME';
    final public const SALES_CHANNEL_FILE_INVALID_TEMPLATE_OVERRIDES = 'FRAMEWORK__SALES_CHANNEL_FILE_INVALID_TEMPLATE_OVERRIDES';
    final public const SALES_CHANNEL_FILE_NOT_FOUND = 'FRAMEWORK__SALES_CHANNEL_FILE_NOT_FOUND';
    final public const SALES_CHANNEL_UNEXPECTED_COMBINED_PRIMARY_KEY = 'FRAMEWORK__SALES_CHANNEL_UNEXPECTED_COMBINED_PRIMARY_KEY';
    final public const PROSPECTIVE_ADDRESS_WITH_CUSTOMER = 'SYSTEM__PROSPECTIVE_ADDRESS_WITH_CUSTOMER';
    final public const PROSPECTIVE_ADDRESS_WITH_COUNTRY = 'SYSTEM__PROSPECTIVE_ADDRESS_WITH_COUNTRY';
    final public const INVALID_REQUEST_PARAMETER_CODE = 'SYSTEM__INVALID_REQUEST_PARAMETER';
    final public const MAINTENANCE_PASSWORD_INVALID_LENGTH = 'SYSTEM__MAINTENANCE_PASSWORD_INVALID_LENGTH';
    final public const MAINTENANCE_PASSWORD_INVALID_SOURCE = 'SYSTEM__MAINTENANCE_PASSWORD_INVALID_SOURCE';
    final public const MAINTENANCE_PASSWORD_INVALID = 'SYSTEM__MAINTENANCE_PASSWORD_INVALID';
    private const INVALID_UUID_MESSAGE_TEMPLATE = 'Provided %s is not a valid UUID';

    public static function tooManyNestedCriteria(int $limit): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::CRITERIA_TOO_MANY_NESTED_CRITERIA,
            'The criteria contains more than {{ limit }} nested criteria.',
            ['limit' => $limit]
        );
    }

    public static function salesChannelNotFound(string $salesChannelId): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::SALES_CHANNEL_DOES_NOT_EXISTS_EXCEPTION,
            'Sales channel with id "{{ salesChannelId }}" not found or not valid!.',
            ['salesChannelId' => $salesChannelId]
        );
    }

    public static function maintenancePasswordInvalidLength(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MAINTENANCE_PASSWORD_INVALID_LENGTH,
            'Maintenance password must be empty to disable it or contain at least 12 characters and at most 72 bytes.'
        );
    }

    public static function maintenancePasswordInvalid(): self
    {
        return new self(
            Response::HTTP_UNAUTHORIZED,
            self::MAINTENANCE_PASSWORD_INVALID,
            'The maintenance password is invalid.'
        );
    }

    public static function maintenancePasswordInvalidSource(): self
    {
        return new self(
            Response::HTTP_FORBIDDEN,
            self::MAINTENANCE_PASSWORD_INVALID_SOURCE,
            'Only Admin API requests may change a sales channel maintenance password.'
        );
    }

    public static function currencyNotFound(string $currencyId): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::CURRENCY_DOES_NOT_EXISTS_EXCEPTION,
            self::$couldNotFindMessage,
            ['entity' => 'currency', 'field' => 'id', 'value' => $currencyId]
        );
    }

    public static function countryStateNotFound(string $countryStateId): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::COUNTRY_STATE_DOES_NOT_EXISTS_EXCEPTION,
            self::$couldNotFindMessage,
            ['entity' => 'country state', 'field' => 'id', 'value' => $countryStateId]
        );
    }

    public static function customerNotFoundByIdException(string $customerId): ShopwareHttpException
    {
        return new CustomerNotFoundByIdException($customerId);
    }

    public static function countryNotFound(string $countryId): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::COUNTRY_DOES_NOT_EXISTS_EXCEPTION,
            self::$couldNotFindMessage,
            ['entity' => 'country', 'field' => 'id', 'value' => $countryId]
        );
    }

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function orderNotFound(string $orderId): self|OrderException
    {
        if (!Feature::isActive('v6.8.0.0')) {
            return OrderException::orderNotFound($orderId);
        }

        return new self(
            Response::HTTP_NOT_FOUND,
            self::ORDER_NOT_FOUND_CODE,
            self::$couldNotFindMessage,
            ['entity' => 'order', 'field' => 'id', 'value' => $orderId]
        );
    }

    public static function noContextData(string $salesChannelId): self
    {
        return new NoContextDataException(
            Response::HTTP_PRECONDITION_FAILED,
            self::NO_CONTEXT_DATA_EXCEPTION,
            'No context data found for SalesChannel "{{ salesChannelId }}"',
            ['salesChannelId' => $salesChannelId]
        );
    }

    public static function invalidLanguageId(): ShopwareHttpException
    {
        return new self(
            Response::HTTP_PRECONDITION_FAILED,
            self::LANGUAGE_INVALID_EXCEPTION,
            \sprintf(self::INVALID_UUID_MESSAGE_TEMPLATE, 'language ID'),
        );
    }

    public static function languageNotFound(string $languageId): ShopwareHttpException
    {
        return new self(
            Response::HTTP_PRECONDITION_FAILED,
            self::LANGUAGE_NOT_FOUND,
            self::$couldNotFindMessage,
            ['entity' => 'language', 'field' => 'id', 'value' => $languageId]
        );
    }

    /**
     * @param array<string> $availableLanguages
     */
    public static function providedLanguageNotAvailable(string $languageId, array $availableLanguages): self
    {
        return new self(
            Response::HTTP_PRECONDITION_FAILED,
            self::SALES_CHANNEL_LANGUAGE_NOT_AVAILABLE_EXCEPTION,
            \sprintf('Provided language "%s" is not in list of available languages: %s', $languageId, implode(', ', $availableLanguages)),
        );
    }

    public static function unknownPaymentMethod(string $paymentMethodId): ShopwareHttpException
    {
        return PaymentException::unknownPaymentMethodById($paymentMethodId);
    }

    /**
     * @deprecated tag:v6.8.0 - will be removed, as the exception is no longer needed, use RestrictDeleteViolationException instead
     */
    public static function salesChannelDomainInUse(?\Throwable $previous = null): ShopwareHttpException
    {
        Feature::triggerDeprecationOrThrow(
            'v6.8.0.0',
            Feature::deprecatedMethodMessage(
                self::class,
                __METHOD__,
                'v6.8.0.0',
                RestrictDeleteViolationException::class
            )
        );

        return new self(
            Response::HTTP_BAD_REQUEST,
            self::SALES_CHANNEL_DOMAIN_IN_USE,
            'The sales channel domain cannot be deleted because it is still referenced in product exports.',
            [],
            $previous
        );
    }

    public static function invalidType(string $message): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_TYPE,
            $message
        );
    }

    public static function invalidCurrencyId(): self
    {
        return new self(
            Response::HTTP_PRECONDITION_FAILED,
            self::CURRENCY_INVALID_EXCEPTION,
            \sprintf(self::INVALID_UUID_MESSAGE_TEMPLATE, 'currency ID'),
        );
    }

    public static function invalidCountryId(): self
    {
        return new self(
            Response::HTTP_PRECONDITION_FAILED,
            self::COUNTRY_INVALID_EXCEPTION,
            \sprintf(self::INVALID_UUID_MESSAGE_TEMPLATE, 'country ID'),
        );
    }

    public static function invalidCountryStateId(): self
    {
        return new self(
            Response::HTTP_PRECONDITION_FAILED,
            self::COUNTRY_STATE_INVALID_EXCEPTION,
            \sprintf(self::INVALID_UUID_MESSAGE_TEMPLATE, 'country state ID'),
        );
    }

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function invalidRequestParameter(string $name): RoutingException|self
    {
        if (!Feature::isActive('v6.8.0.0')) {
            return RoutingException::invalidRequestParameter($name);
        }

        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_REQUEST_PARAMETER_CODE,
            'The parameter "{{ parameter }}" is invalid.',
            ['parameter' => $name]
        );
    }

    public static function customerNotLoggedIn(): CartException
    {
        return CartException::customerNotLoggedIn();
    }

    public static function prospectiveAddressWithCustomer(string $field): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::PROSPECTIVE_ADDRESS_WITH_CUSTOMER,
            'The field "{{ field }}" is only accepted without a logged in customer, use "{{ field }}Id" instead.',
            ['field' => $field],
        );
    }

    public static function prospectiveAddressWithCountry(string $field): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::PROSPECTIVE_ADDRESS_WITH_COUNTRY,
            'The field "{{ field }}" can not be sent together with "shippingAddress", the context country is taken from the shipping address.',
            ['field' => $field],
        );
    }

    public static function contextPermissionsLocked(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::SALES_CHANNEL_CONTEXT_PERMISSIONS_LOCKED,
            'Context permission in SalesChannel context already locked.'
        );
    }

    public static function taxNotFound(string $taxId): self
    {
        return new self(
            Response::HTTP_PRECONDITION_FAILED,
            self::TAX_DOES_NOT_EXISTS_EXCEPTION,
            self::$couldNotFindMessage,
            ['entity' => 'tax', 'field' => 'id', 'value' => $taxId]
        );
    }

    public static function customerGroupNotFound(string $customerGroupId): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::CUSTOMER_GROUP_DOES_NOT_EXISTS_EXCEPTION,
            self::$couldNotFindMessage,
            ['entity' => 'customer group', 'field' => 'id', 'value' => $customerGroupId]
        );
    }

    public static function shippingMethodNotFound(string $shippingMethodId): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::SHIPPING_METHOD_DOES_NOT_EXISTS_EXCEPTION,
            self::$couldNotFindMessage,
            ['entity' => 'shipping method', 'field' => 'id', 'value' => $shippingMethodId]
        );
    }

    public static function encodingInvalidStructException(string $context): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::ENCODING_INVALID_STRUCT_EXCEPTION,
            'Invalid struct: "{{ context }}"',
            ['context' => $context]
        );
    }

    public static function contextTokenNotAccessible(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::CONTEXT_TOKEN_NOT_ACCESSIBLE,
            'The context token is not accessible in Twig rendering context, as the token should never be leaked in HTML content.',
        );
    }

    public static function encodingMissingAggregationException(int|string $key, int $index): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::ENCODING_MISSING_AGGREGATION_EXCEPTION,
            'Can not find encoded aggregation "{{ key }}" for data index "{{ index }}"',
            ['key' => $key, 'index' => $index]
        );
    }

    #[ReturnTypeNarrowing(version: 'v6.8.0', newType: 'self')]
    public static function missingAssociation(string $association): self|OrderException
    {
        if (!Feature::isActive('v6.8.0.0')) {
            return OrderException::missingAssociation($association);
        }

        return new self(
            Response::HTTP_BAD_REQUEST,
            self::MISSING_ORDER_ASSOCIATION_CODE,
            'The required association "{{ association }}" is missing .',
            ['association' => $association]
        );
    }

    public static function invalidMappingOperation(string $message): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::SALES_CHANNEL_MAPPING_INVALID_OPERATION,
            $message,
        );
    }

    public static function invalidSalesChannelFilePath(string $path): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::SALES_CHANNEL_FILE_INVALID_PATH,
            'The sales channel file path "{{ path }}" is invalid.',
            ['path' => $path]
        );
    }

    public static function invalidSalesChannelFileFamily(string $fileFamily): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::SALES_CHANNEL_FILE_INVALID_FILE_FAMILY,
            'The sales channel file family "{{ fileFamily }}" is invalid.',
            ['fileFamily' => $fileFamily]
        );
    }

    public static function missingSalesChannelFileName(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::SALES_CHANNEL_FILE_MISSING_FILE_NAME,
            'Parameter "fileName" must be a string.'
        );
    }

    public static function invalidSalesChannelFileTemplateOverrides(): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::SALES_CHANNEL_FILE_INVALID_TEMPLATE_OVERRIDES,
            'Parameter "templateOverrides" must be an object.'
        );
    }

    public static function salesChannelFileNotFound(string $fileFamily, string $fileName): self
    {
        return new self(
            Response::HTTP_NOT_FOUND,
            self::SALES_CHANNEL_FILE_NOT_FOUND,
            'Could not find sales channel file "{{ fileFamily }}/{{ fileName }}".',
            ['fileFamily' => $fileFamily, 'fileName' => $fileName]
        );
    }

    /**
     * @param list<string> $permissions
     */
    public static function missingPrivileges(array $permissions): ShopwareHttpException
    {
        return new MissingPrivilegeException($permissions);
    }

    public static function unexpectedCombinedPrimaryKey(string $entityName): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::SALES_CHANNEL_UNEXPECTED_COMBINED_PRIMARY_KEY,
            'Expected a single field primary key for entity "{{ entityName }}", but got a combined primary key.',
            ['entityName' => $entityName]
        );
    }

    /**
     * The Store API MCP server reports a missing tool result like the Admin API server does.
     */
    public static function mcpToolResultNotFound(string $id): ResourceNotFoundException
    {
        return McpException::toolResultNotFound($id);
    }
}
