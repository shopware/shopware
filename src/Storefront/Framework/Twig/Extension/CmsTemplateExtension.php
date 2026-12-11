<?php declare(strict_types=1);

namespace Shopware\Storefront\Framework\Twig\Extension;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Adapter\Twig\TemplateFinderInterface;
use Shopware\Core\Framework\Log\Package;
use Shopware\Storefront\Framework\StorefrontFrameworkException;
use Twig\Error\LoaderError;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * @internal
 */
#[Package('discovery')]
class CmsTemplateExtension extends AbstractExtension
{
    public function __construct(
        private readonly TemplateFinderInterface $templateFinder,
        private readonly LoggerInterface $logger,
        private readonly string $environment,
        private readonly bool $enforceThrow,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('sw_has_cms_template', $this->hasCmsTemplate(...)),
        ];
    }

    public function hasCmsTemplate(string $template): bool
    {
        try {
            $this->templateFinder->find($template);

            return true;
        } catch (LoaderError $error) {
            $exception = StorefrontFrameworkException::cmsTemplateNotFound($template, $error);
        }

        if ($this->enforceThrow || $this->environment !== 'prod') {
            throw $exception;
        }

        $this->logger->error($exception->getMessage(), ['exception' => $exception]);

        return false;
    }
}
