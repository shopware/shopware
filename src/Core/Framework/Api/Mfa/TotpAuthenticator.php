<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Api\Mfa;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use OTPHP\TOTP;
use Shopware\Core\Framework\Log\Package;

/**
 * @internal
 */
#[Package('framework')]
final class TotpAuthenticator
{
    /**
     * @return array{secret: string, qr: string}
     */
    public function create(string $username): array
    {
        $totp = TOTP::generate()->withIssuer('Shopware')->withLabel(str_replace(':', '-', $username) ?: 'Administration');
        $writer = new Writer(new ImageRenderer(new RendererStyle(256), new SvgImageBackEnd()));

        return [
            'secret' => $totp->getSecret(),
            'qr' => 'data:image/svg+xml;base64,' . base64_encode($writer->writeString($totp->getProvisioningUri())),
        ];
    }

    public function match(#[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code, int $now, int $lastStep): ?int
    {
        if ($secret === '' || !preg_match('/^[0-9]{6}$/D', $code)) {
            return null;
        }
        $totp = TOTP::createFromSecret($secret);
        $current = intdiv($now, 30);
        foreach ([$current, $current - 1, $current + 1] as $step) {
            if ($step >= 0 && $step > $lastStep && hash_equals($totp->at($step * 30), $code)) {
                return $step;
            }
        }

        return null;
    }
}
