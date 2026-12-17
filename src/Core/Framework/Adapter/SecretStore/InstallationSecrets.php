<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\SecretStore;

use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
final class InstallationSecrets
{
    public static function configuration(string $path, #[\SensitiveParameter] string $appSecret): string
    {
        if (is_file($path)) {
            // Preserve key material verbatim, including references and the fallback on legacy installations.
            preg_match_all('/^(?:export\s+)?(?:SHOPWARE_(?:ENCRYPTION_KEY|PREVIOUS_ENCRYPTION_KEY|PREVIOUS_APP_SECRET)|APP_SECRET)=.*$/m', (string) file_get_contents($path), $matches);
            if ($matches[0] !== []) {
                $keys = implode(\PHP_EOL, $matches[0]) . \PHP_EOL;

                return preg_match('/^(?:export\s+)?APP_SECRET=/m', $keys) ? $keys : 'APP_SECRET=' . $appSecret . \PHP_EOL . $keys;
            }
        }

        return 'APP_SECRET=' . $appSecret . \PHP_EOL . 'SHOPWARE_ENCRYPTION_KEY=' . base64_encode(random_bytes(32)) . \PHP_EOL;
    }
}
