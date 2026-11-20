<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Adapter\Twig;

use Shopware\Core\Framework\Adapter\AdapterException;
use Shopware\Core\Framework\Log\Package;
use Symfony\Bridge\Twig\Extension\HttpKernelRuntime;
use Symfony\Component\HttpKernel\Controller\ControllerReference;

/**
 * Checks what a template hands to `fragment_uri()`, `render()`, and `render_*()` before Symfony renders it.
 *
 * Inline rendering of the fragment path parses the URL into an unrouted sub-request and does not check
 * its signature, so a fragment URL is rejected.
 * A controller reference is rebuilt through {@see TwigControllerAllowlist}, because a template can re-initialize
 * a reference that {@see \Shopware\Core\Framework\Adapter\Twig\Extension\TwigControllerExtension} returned.
 * The `alt` option is a second URI that Symfony renders or emits, so it is checked the same way.
 *
 * @internal
 */
#[Package('framework')]
class TwigFragmentRuntime
{
    public function __construct(
        private readonly HttpKernelRuntime $httpKernelRuntime,
        private readonly TwigControllerAllowlist $allowlist,
        private readonly string $fragmentPath,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function renderFragment(string|ControllerReference $uri, array $options = []): string
    {
        return $this->httpKernelRuntime->renderFragment($this->checkUri($uri), $this->checkOptions($options));
    }

    /**
     * @param array<string, mixed> $options
     */
    public function renderFragmentStrategy(string $strategy, string|ControllerReference $uri, array $options = []): string
    {
        return $this->httpKernelRuntime->renderFragmentStrategy($strategy, $this->checkUri($uri), $this->checkOptions($options));
    }

    public function generateFragmentUri(ControllerReference $controller, bool $absolute = false, bool $strict = true, bool $sign = true): string
    {
        return $this->httpKernelRuntime->generateFragmentUri($this->checkReference($controller), $absolute, $strict, $sign);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function checkOptions(array $options): array
    {
        if (!isset($options['alt'])) {
            return $options;
        }

        $alt = $options['alt'];
        if (!\is_string($alt) && !$alt instanceof ControllerReference) {
            throw AdapterException::twigFragmentUriNotAllowed();
        }

        $options['alt'] = $this->checkUri($alt);

        return $options;
    }

    private function checkUri(string|ControllerReference $uri): string|ControllerReference
    {
        if ($uri instanceof ControllerReference) {
            return $this->checkReference($uri);
        }

        if ($this->isFragmentUri($uri)) {
            throw AdapterException::twigFragmentUriNotAllowed();
        }

        return $uri;
    }

    private function checkReference(ControllerReference $reference): ControllerReference
    {
        return $this->allowlist->reference($reference->controller, $reference->attributes, $reference->query);
    }

    private function isFragmentUri(string $uri): bool
    {
        $path = parse_url($uri, \PHP_URL_PATH);
        if (!\is_string($path) || $path === '') {
            return false;
        }

        // Request::create() prefixes a relative path with a slash, so "_fragment" reaches the fragment path as well.
        $path = '/' . trim(rawurldecode($path), '/');
        $fragmentPath = '/' . trim($this->fragmentPath, '/');

        return $path === $fragmentPath || str_ends_with($path, $fragmentPath);
    }
}
