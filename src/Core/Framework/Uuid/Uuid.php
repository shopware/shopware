<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Uuid;

use Ramsey\Uuid\Generator\RandomGeneratorFactory;
use Ramsey\Uuid\Generator\UnixTimeGenerator;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Exception\InvalidUuidException;
use Shopware\Core\Framework\Uuid\Exception\InvalidUuidLengthException;

#[Package('framework')]
class Uuid
{
    /**
     * Regular expression pattern for matching a valid UUID of any variant.
     */
    final public const VALID_PATTERN = '^[0-9a-f]{32}$';

    private static ?UnixTimeGenerator $generator = null;

    /**
     * @return non-empty-string
     */
    public static function randomHex(): string
    {
        /** @var non-empty-string */
        return bin2hex(self::randomBytes());
    }

    /**
     * same as Ramsey\Uuid\UuidFactory->uuidFromBytesAndVersion without using a transfer object
     *
     * @return non-empty-string
     */
    public static function randomBytes(): string
    {
        if (self::$generator === null) {
            self::$generator = new UnixTimeGenerator((new RandomGeneratorFactory())->getGenerator());
        }
        $bytes = self::$generator->generate();

        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x70);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return $bytes;
    }

    /**
     * @throws InvalidUuidLengthException
     *
     * @return non-empty-string
     */
    public static function fromBytesToHex(string $bytes): string
    {
        $length = \strlen($bytes);
        if ($length !== 16) {
            throw UuidException::invalidUuidLength($length, bin2hex($bytes));
        }

        return bin2hex($bytes);
    }

    /**
     * @template TArrayKey of array-key
     *
     * @param array<TArrayKey, string> $bytesList
     *
     * @return array<TArrayKey, non-empty-string>
     */
    public static function fromBytesToHexList(array $bytesList): array
    {
        return array_map(static function (string $bytes): string {
            return self::fromBytesToHex($bytes);
        }, $bytesList);
    }

    /**
     * @template TArrayKey of array-key
     *
     * @param array<TArrayKey, string> $uuids
     *
     * @return array<TArrayKey, non-empty-string>
     */
    public static function fromHexToBytesList(array $uuids): array
    {
        return array_map(static function (string $uuid): string {
            return self::fromHexToBytes($uuid);
        }, $uuids);
    }

    /**
     * @throws InvalidUuidException
     *
     * @return non-empty-string
     */
    public static function fromHexToBytes(string $uuid): string
    {
        if ($bin = @hex2bin($uuid)) {
            return $bin;
        }

        throw UuidException::invalidUuid($uuid);
    }

    /**
     * Generates a md5 binary, to hash the string and returns a UUID in hex
     */
    public static function fromStringToHex(string $string): string
    {
        return self::fromBytesToHex(Hasher::hashBinary($string, 'md5'));
    }

    public static function isValid(string $id): bool
    {
        // D: $ must not match before a trailing newline
        return (bool) preg_match('/' . self::VALID_PATTERN . '/D', $id);
    }
}
