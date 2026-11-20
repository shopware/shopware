<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Twig\Extension;

use Shopware\Core\Framework\Adapter\Twig\TwigControllerAllowlist;
use Shopware\Core\Framework\Adapter\Twig\TwigFragmentRuntime;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpKernel\Controller\ControllerReference;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Replaces Symfony's Twig `controller()`, `fragment_uri()`, `render()`, and `render_*()` functions.
 *
 * A template-built controller reference is rendered as an unrouted sub-request, so the template would otherwise
 * choose the PHP callable and the routing attributes. Only explicitly allowed actions may be referenced, and
 * the template cannot supply route identity, access attributes, or the request context.
 * The render functions check every controller reference again and reject a fragment URL, also as the `alt` fallback.
 *
 * @internal
 */
#[Package('framework')]
class TwigControllerExtension extends AbstractExtension
{
    public function __construct(
        private readonly TwigControllerAllowlist $allowlist,
    ) {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('controller', $this->controller(...)),
            new TwigFunction('fragment_uri', [TwigFragmentRuntime::class, 'generateFragmentUri']),
            new TwigFunction('render', [TwigFragmentRuntime::class, 'renderFragment'], ['is_safe' => ['html']]),
            new TwigFunction('render_*', [TwigFragmentRuntime::class, 'renderFragmentStrategy'], ['is_safe' => ['html']]),
        ];
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $query
     */
    public function controller(string $controller, array $attributes = [], array $query = []): ControllerReference
    {
        return $this->allowlist->reference($controller, $attributes, $query);
    }
}
