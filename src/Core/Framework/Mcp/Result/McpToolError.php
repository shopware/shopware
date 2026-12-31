<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Result;

use Shopware\Core\Framework\Log\Package;

/**
 * @experimental stableVersion:v6.8.0
 *
 * A tool failure with a stable code, so every output format can express it: MCP `isError`, an error
 * object, or a status code. The message is for the model and the user; the code is for clients.
 *
 * A failure of a write names where it happened: `pointer` is a JSON pointer into the record, for example
 * `/price/0/gross`, and `recordIndex` is the position of the record in the payload. Both are null when the
 * failure is not tied to a field or a record. The codes are listed in src/Core/Framework/Mcp/docs/error-codes.md.
 */
#[Package('framework')]
final readonly class McpToolError
{
    public const TOOL_ERROR = 'tool_error';

    public const MISSING_PRIVILEGE = 'missing_privilege';

    public const INVALID_ARGUMENTS = 'invalid_arguments';

    public const NOT_FOUND = 'not_found';

    public const VALIDATION_FAILED = 'validation_failed';

    public const REQUIRED_FIELD_MISSING = 'required_field_missing';

    public const UNKNOWN_FIELD = 'unknown_field';

    public const READ_ONLY_FIELD = 'read_only_field';

    public const REFERENCE_NOT_FOUND = 'reference_not_found';

    public const DUPLICATE_VALUE = 'duplicate_value';

    public const DELETE_RESTRICTED = 'delete_restricted';

    public const WRITE_FAILED = 'write_failed';

    public const INTERNAL_ERROR = 'internal_error';

    /**
     * The app behind an app tool failed: it answered with a non-2xx status or an empty body, could not be reached, or its subrequest threw.
     */
    public const APP_ERROR = 'app_error';

    /**
     * Every error code a tool can fail with.
     */
    public const CODES = [
        self::TOOL_ERROR,
        self::MISSING_PRIVILEGE,
        self::INVALID_ARGUMENTS,
        self::NOT_FOUND,
        self::VALIDATION_FAILED,
        self::REQUIRED_FIELD_MISSING,
        self::UNKNOWN_FIELD,
        self::READ_ONLY_FIELD,
        self::REFERENCE_NOT_FOUND,
        self::DUPLICATE_VALUE,
        self::DELETE_RESTRICTED,
        self::WRITE_FAILED,
        self::INTERNAL_ERROR,
        self::APP_ERROR,
    ];

    /**
     * @param array<string, mixed> $details
     * @param string|null $pointer JSON pointer to the field inside the record, for example `/price/0/gross`
     * @param int|null $recordIndex position of the failed record in the payload, starting at 0
     */
    public function __construct(
        public string $message,
        public string $code = self::TOOL_ERROR,
        public array $details = [],
        public ?string $pointer = null,
        public ?int $recordIndex = null,
    ) {
    }
}
