<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Adapter\Twig\Extension\Fixture;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;

/**
 * Tagged for Twig rendering and not registered on a route-scope whitelist.
 *
 * @internal
 */
#[Package('framework')]
#[AsController]
class AllowedFragmentController
{
    public function renderAction(): Response
    {
        return new Response('allowed-fragment-controller');
    }

    public function renderContextAction(?Context $context, string $label): Response
    {
        $marker = 'none';
        if ($context?->hasState('template-chosen')) {
            $marker = 'template';
        } elseif ($context?->hasState('request-resolved')) {
            $marker = 'request';
        } elseif ($context !== null) {
            $marker = 'other';
        }

        return new Response($marker . ':' . $label);
    }

    public function renderNamedContextArgumentAction(string $context): Response
    {
        return new Response($context);
    }
}
