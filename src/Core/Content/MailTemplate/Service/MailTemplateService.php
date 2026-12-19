<?php declare(strict_types=1);

namespace Shopware\Core\Content\MailTemplate\Service;

use Shopware\Core\Content\MailTemplate\MailTemplateCollection;
use Shopware\Core\Content\MailTemplate\MailTemplateEntity;
use Shopware\Core\Content\MailTemplate\MailTemplateException;
use Shopware\Core\Content\MailTemplate\Request\PreviewRequest;
use Shopware\Core\Content\MailTemplate\Request\SimulateRequest;
use Shopware\Core\Content\MailTemplate\Service\Event\MailTemplateRenderContextEvent;
use Shopware\Core\Content\MailTemplate\Validation\MailTemplateRenderResult;
use Shopware\Core\Framework\Adapter\Translation\AbstractTranslator;
use Shopware\Core\Framework\Adapter\Twig\StringTemplateRenderer;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Collection;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\System\Locale\LanguageLocaleCodeProvider;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * @internal
 */
#[Package('after-sales')]
class MailTemplateService
{
    /**
     * @param EntityRepository<MailTemplateCollection> $mailTemplateRepository
     */
    public function __construct(
        private readonly EntityRepository $mailTemplateRepository,
        private readonly StringTemplateRenderer $templateRenderer,
        private readonly MailDataProvider $mailDataProvider,
        private readonly MailDataSimulator $mailDataSimulator,
        private readonly MailTemplateContentBuilder $mailTemplateContentBuilder,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly AbstractTranslator $translator,
        private readonly LanguageLocaleCodeProvider $languageLocaleProvider,
    ) {
    }

    public function loadTemplate(string $templateId, Context $context): MailTemplateEntity
    {
        $criteria = new Criteria([$templateId]);
        $criteria->addAssociation('mailTemplateType');
        $criteria->addAssociation('media.media');
        $mailTemplate = $this->mailTemplateRepository->search($criteria, $context)->getEntities()->first();

        if ($mailTemplate === null) {
            throw MailTemplateException::templateNotFound();
        }

        \assert($mailTemplate instanceof MailTemplateEntity);

        return $mailTemplate;
    }

    /**
     * @return array<int|string, MailTemplateRenderResult>
     */
    public function simulate(
        SimulateRequest $simulateRequest,
        Context $context,
    ): array {
        $renderedResult = [];

        $templateData = $this->mailDataSimulator->getTemplateData($simulateRequest->eventName, $context, $simulateRequest->salesChannel);
        $templateData = $this->enrichTemplateDataForRendering($templateData, $context, $simulateRequest->salesChannel);

        $salesChannelId = $simulateRequest->salesChannel?->getId();
        $injectTranslator = $salesChannelId !== null && $this->translator->getSnippetSetId() === null;

        try {
            if ($injectTranslator) {
                $this->injectTranslator($context, $salesChannelId);
            }

            if (!$simulateRequest->strictRendering) {
                $this->templateRenderer->enableTestMode();
            }

            foreach ($simulateRequest->templateParts as $key => $content) {
                try {
                    $rendered = $this->templateRenderer->render(
                        $content,
                        $templateData,
                        $context,
                        $this->shouldEscapeHtml($key),
                    );

                    $renderedResult[$key] = MailTemplateRenderResult::success($rendered);
                } catch (\Throwable $e) {
                    $renderedResult[$key] = MailTemplateRenderResult::errorFromThrowable($e);
                }
            }

            if (!$simulateRequest->strictRendering) {
                $this->templateRenderer->disableTestMode();
            }
        } finally {
            if ($injectTranslator) {
                $this->translator->resetInjection();
            }
        }

        return $renderedResult;
    }

    /**
     * @return array<int|string, MailTemplateRenderResult>
     */
    public function preview(
        PreviewRequest $request,
        Context $context,
    ): array {
        $renderedResult = [];

        $templateData = $this->mailDataProvider->getTemplateData(
            $request->mailTemplate,
            $request->entityMapping,
            $context,
            $request->templateData
        );
        $templateData = $this->enrichTemplateDataForRendering($templateData, $context, $request->salesChannel);

        $salesChannelId = $request->salesChannel?->getId();
        $injectTranslator = $salesChannelId !== null && $this->translator->getSnippetSetId() === null;

        try {
            if ($injectTranslator) {
                $this->injectTranslator($context, $salesChannelId);
            }

            if (!$request->strictRendering) {
                $this->templateRenderer->enableTestMode();
            }

            $templateContent = $this->getTemplateContent($request->mailTemplate);

            if ($request->includeHeaderFooter) {
                $templateContent = array_replace(
                    $templateContent,
                    $this->mailTemplateContentBuilder->build([
                        'contentPlain' => $templateContent['contentPlain'],
                        'contentHtml' => $templateContent['contentHtml'],
                    ], $request->salesChannel)
                );
            }

            foreach ($templateContent as $key => $value) {
                try {
                    $rendered = $this->templateRenderer->render(
                        $value,
                        $templateData,
                        $context,
                        $this->shouldEscapeHtml($key),
                    );

                    $renderedResult[$key] = MailTemplateRenderResult::success($rendered);
                } catch (\Throwable $e) {
                    $renderedResult[$key] = MailTemplateRenderResult::errorFromThrowable($e);
                }
            }

            if (!$request->strictRendering) {
                $this->templateRenderer->disableTestMode();
            }
        } finally {
            if ($injectTranslator) {
                $this->translator->resetInjection();
            }
        }

        return $renderedResult;
    }

    /**
     * @return array<string,int|string|bool>[]
     */
    public function getAvailableVariables(
        string $flowEvent,
        Context $context,
        ?string $parentVariablePath = '',
    ): array {
        $templateData = $this->mailDataSimulator->getTemplateData($flowEvent, $context);

        if ($parentVariablePath === null || $parentVariablePath === '') {
            return \array_map(
                fn (string $fieldName): array => [
                    'fieldName' => $fieldName,
                    'hasChildren' => \is_object($templateData[$fieldName])
                        || (\is_array($templateData[$fieldName]) && $templateData[$fieldName] !== []),
                ],
                \array_keys($templateData)
            );
        }

        $fieldPathParts = \explode('.', $parentVariablePath);

        foreach ($fieldPathParts as $fieldPathPart) {
            if ($templateData instanceof Collection) {
                if ($fieldPathPart !== 'first') {
                    return [];
                }

                $templateData = $templateData->first();

                continue;
            }

            if ($templateData instanceof Struct) {
                $templateData = $templateData->jsonSerialize();
            }

            if (!\is_array($templateData) || !\array_key_exists($fieldPathPart, $templateData)) {
                return [];
            }

            $templateData = $templateData[$fieldPathPart];
        }

        if ($templateData instanceof Collection) {
            $first = $templateData->first();

            if ($first === null) {
                return [];
            }

            return [[
                'fieldName' => 'first',
                'hasChildren' => \is_object($first) || (\is_array($first) && $first !== []),
            ]];
        }

        if ($templateData instanceof Struct) {
            $templateData = $templateData->jsonSerialize();
        }

        if (!\is_array($templateData)) {
            return [];
        }

        return \array_map(
            fn (int|string $fieldName): array => [
                'fieldName' => $fieldName,
                'hasChildren' => \is_object($templateData[$fieldName])
                    || (\is_array($templateData[$fieldName]) && $templateData[$fieldName] !== []),
            ],
            \array_keys($templateData)
        );
    }

    /**
     * @return array{
     *     subject: string,
     *     senderName: string,
     *     contentHtml: string,
     *     contentPlain: string
     * }
     */
    private function getTemplateContent(MailTemplateEntity $mailTemplate): array
    {
        return [
            'subject' => $this->translatedOrOwn($mailTemplate->getTranslation('subject'), $mailTemplate->getSubject()),
            'senderName' => $this->translatedOrOwn($mailTemplate->getTranslation('senderName'), $mailTemplate->getSenderName()),
            'contentHtml' => $this->translatedOrOwn($mailTemplate->getTranslation('contentHtml'), $mailTemplate->getContentHtml()),
            'contentPlain' => $this->translatedOrOwn($mailTemplate->getTranslation('contentPlain'), $mailTemplate->getContentPlain()),
        ];
    }

    /**
     * The translated value includes content inherited from the parent or system language.
     */
    private function translatedOrOwn(mixed $translated, ?string $own): string
    {
        return \is_string($translated) ? $translated : ($own ?? '');
    }

    private function injectTranslator(Context $context, string $salesChannelId): void
    {
        $this->translator->injectSettings(
            $salesChannelId,
            $context->getLanguageId(),
            $this->languageLocaleProvider->getLocaleForLanguageId($context->getLanguageId()),
            $context
        );
    }

    private function shouldEscapeHtml(string $templatePart): bool
    {
        return \in_array($templatePart, ['contentHtml', 'headerHtml', 'footerHtml'], true);
    }

    /**
     * @param array<string, mixed> $templateData
     *
     * @return array<string, mixed>
     */
    private function enrichTemplateDataForRendering(array $templateData, Context $context, ?SalesChannelEntity $salesChannel): array
    {
        $templateSalesChannel = $templateData['salesChannel'] ?? null;
        if (!$salesChannel instanceof SalesChannelEntity && $templateSalesChannel instanceof SalesChannelEntity) {
            $salesChannel = $templateSalesChannel;
        }

        if ($salesChannel instanceof SalesChannelEntity) {
            $templateData['salesChannel'] ??= $salesChannel;
            $templateData['salesChannelId'] ??= $salesChannel->getId();
        }

        $event = new MailTemplateRenderContextEvent($templateData, $context, $salesChannel);
        $this->eventDispatcher->dispatch($event);

        return $event->getTemplateData();
    }
}
