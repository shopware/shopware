<?php declare(strict_types=1);

namespace Shopware\Core\System\SalesChannel\Extension;

use Shopware\Core\Framework\Extensions\Extension;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SalesChannel\ContextTokenResponse;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * @public
 *
 * @codeCoverageIgnore
 *
 * @extends Extension<ContextTokenResponse>
 */
#[Package('discovery')]
final class MaintenancePasswordRouteExtension extends Extension
{
    public const NAME = 'maintenance-password-route.authenticate';

    /**
     * @internal Shopware owns the constructor; the properties are public API.
     */
    public function __construct(
        public readonly RequestDataBag $data,
        public readonly Request $request,
        public readonly SalesChannelContext $context,
    ) {
    }
}
