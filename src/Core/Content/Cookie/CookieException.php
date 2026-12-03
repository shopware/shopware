<?php

declare(strict_types=1);

namespace Shopware\Core\Content\Cookie;

use Shopware\Core\Content\Cookie\ConsentLog\CookieConsentRecord;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\HttpException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;

#[Package('discovery')]
class CookieException extends HttpException
{
    final public const NOT_ALLOWED_PROPERTY_ASSIGNMENT = 'CONTENT__COOKIE_NOT_ALLOWED_PROPERTY_ASSIGNMENT';
    final public const HASH_GENERATION_FAILED = 'CONTENT__COOKIE_HASH_GENERATION_FAILED';
    final public const CONSENT_LOG_STORAGE_NOT_FOUND = 'CONTENT__COOKIE_CONSENT_LOG_STORAGE_NOT_FOUND';
    final public const INVALID_CONSENT_ID = 'CONTENT__COOKIE_INVALID_CONSENT_ID';
    final public const INVALID_CONSENT_SNAPSHOT_JSON = 'CONTENT__COOKIE_INVALID_CONSENT_SNAPSHOT_JSON';

    public static function notAllowedPropertyAssignment(string $propertyToBeAssigned, string $alreadyAssignedProperty): self
    {
        return new self(
            Response::HTTP_FORBIDDEN,
            self::NOT_ALLOWED_PROPERTY_ASSIGNMENT,
            'Property "{{ propertyToBeAssigned }}" cannot be set, as "{{ alreadyAssignedProperty }}" is already set.',
            ['propertyToBeAssigned' => $propertyToBeAssigned, 'alreadyAssignedProperty' => $alreadyAssignedProperty],
        );
    }

    /**
     * @deprecated tag:v6.9.0 - Will be removed as it will be unused with the next major version
     *
     * @param array<string, mixed> $cookieGroup
     */
    public static function invalidLegacyCookieGroupProvided(array $cookieGroup): self
    {
        Feature::triggerDeprecationOrThrow('v6.9.0.0', Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.9.0.0'), silentUntil: 'v6.8.0.0');

        try {
            $encodedCookieGroup = json_encode($cookieGroup, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $encodedCookieGroup = 'Could not encode cookie group to JSON';
        }

        return new self(
            Response::HTTP_BAD_REQUEST,
            'CONTENT__COOKIE_INVALID_LEGACY_COOKIE_GROUP_PROVIDED',
            'Invalid legacy cookie group provided: {{ cookieGroup }}. The key "snippet_name" is required.',
            ['cookieGroup' => $encodedCookieGroup],
        );
    }

    /**
     * @deprecated tag:v6.9.0 - Will be removed as it will be unused with the next major version
     *
     * @param array<string, mixed> $entry
     */
    public static function invalidLegacyCookieEntryProvided(array $entry): self
    {
        Feature::triggerDeprecationOrThrow('v6.9.0.0', Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.9.0.0'), silentUntil: 'v6.8.0.0');

        try {
            $encodedEntry = json_encode($entry, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $encodedEntry = 'Could not encode cookie entry to JSON';
        }

        return new self(
            Response::HTTP_BAD_REQUEST,
            'CONTENT__COOKIE_INVALID_LEGACY_COOKIE_ENTRY_PROVIDED',
            'Invalid legacy cookie entry provided: {{ entry }}. The key "cookie" is required.',
            ['entry' => $encodedEntry],
        );
    }

    public static function hashGenerationFailed(string $reason): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::HASH_GENERATION_FAILED,
            'Failed to generate cookie configuration hash: {{ reason }}',
            ['reason' => $reason],
        );
    }

    /**
     * @param list<string> $availableStorages
     */
    public static function consentLogStorageNotFound(string $storage, array $availableStorages): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::CONSENT_LOG_STORAGE_NOT_FOUND,
            'The cookie consent log storage "{{ storage }}" is not available. Available storages are: "{{ availableStorages }}".',
            ['storage' => $storage, 'availableStorages' => implode('", "', $availableStorages)],
        );
    }

    public static function invalidConsentId(string $consentId): self
    {
        return new self(
            Response::HTTP_BAD_REQUEST,
            self::INVALID_CONSENT_ID,
            'The cookie consent id "{{ consentId }}" does not match the pattern {{ pattern }}',
            ['consentId' => $consentId, 'pattern' => CookieConsentRecord::CONSENT_ID_PATTERN],
        );
    }

    public static function invalidConsentSnapshotJson(string $configHash): self
    {
        return new self(
            Response::HTTP_INTERNAL_SERVER_ERROR,
            self::INVALID_CONSENT_SNAPSHOT_JSON,
            'Expected a JSON object for cookie consent snapshot "{{ configHash }}".',
            ['configHash' => $configHash],
        );
    }
}
