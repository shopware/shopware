<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Mail\Service;

use Monolog\Level;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Mail\Service\AbstractMailFactory;
use Shopware\Core\Content\Mail\Service\AbstractMailSender;
use Shopware\Core\Content\Mail\Service\Mail;
use Shopware\Core\Content\Mail\Service\MailService;
use Shopware\Core\Content\Mail\Telemetry\MailMetricsInstrumentor;
use Shopware\Core\Content\MailTemplate\Service\Event\MailBeforeSentEvent;
use Shopware\Core\Content\MailTemplate\Service\Event\MailBeforeValidateEvent;
use Shopware\Core\Content\MailTemplate\Service\Event\MailErrorEvent;
use Shopware\Core\Content\MailTemplate\Service\Event\MailSentEvent;
use Shopware\Core\Content\MailTemplate\Service\Event\MailTemplateRenderContextEvent;
use Shopware\Core\Content\MailTemplate\Service\MailTemplateContentBuilder;
use Shopware\Core\Content\Media\MediaCollection;
use Shopware\Core\Content\Media\MediaEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Adapter\Translation\AbstractTranslator;
use Shopware\Core\Framework\Adapter\Twig\StringTemplateRenderer;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Event\ShopwareEvent;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataValidator;
use Shopware\Core\System\Locale\LanguageLocaleCodeProvider;
use Shopware\Core\System\SalesChannel\SalesChannelCollection;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\HeaderInterface;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(MailService::class)]
class MailServiceTest extends TestCase
{
    /**
     * @var Stub&StringTemplateRenderer
     */
    private StringTemplateRenderer $templateRenderer;

    /**
     * @var MockObject&AbstractMailFactory
     */
    private AbstractMailFactory $mailFactory;

    /**
     * @var Stub&EventDispatcherInterface
     */
    private EventDispatcherInterface $eventDispatcher;

    /**
     * @var MockObject&EntityRepository<SalesChannelCollection>
     */
    private EntityRepository $salesChannelRepository;

    /**
     * @var Stub&LoggerInterface
     */
    private LoggerInterface $logger;

    /**
     * @var Stub&AbstractMailSender
     */
    private AbstractMailSender $mailSender;

    /**
     * @var Stub&LanguageLocaleCodeProvider
     */
    private LanguageLocaleCodeProvider $languageLocaleCodeProvider;

    protected function setUp(): void
    {
        $this->mailFactory = $this->createMock(AbstractMailFactory::class);
        $this->eventDispatcher = static::createStub(EventDispatcherInterface::class);
        $this->templateRenderer = static::createStub(StringTemplateRenderer::class);
        $this->salesChannelRepository = $this->createMock(EntityRepository::class);
        $this->logger = static::createStub(LoggerInterface::class);
        $this->mailSender = static::createStub(AbstractMailSender::class);
        $this->languageLocaleCodeProvider = static::createStub(LanguageLocaleCodeProvider::class);
    }

    public function testSendMailSuccess(): void
    {
        $salesChannelId = Uuid::randomHex();

        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId($salesChannelId);
        $context = Context::createDefaultContext();

        $salesChannelResult = new EntitySearchResult(
            'sales_channel',
            1,
            new SalesChannelCollection([$salesChannel]),
            null,
            new Criteria(),
            $context
        );

        $this->salesChannelRepository->expects($this->once())->method('search')->willReturn($salesChannelResult);

        $data = [
            'recipients' => ['me@shopware.com' => 'me'],
            'senderName' => 'me',
            'senderEmail' => 'me@shopware.com',
            'subject' => 'Test email',
            'contentPlain' => 'Content plain',
            'contentHtml' => 'Content html',
            'salesChannelId' => $salesChannelId,
        ];

        $email = (new Mail())->subject($data['subject'])
            ->html($data['contentHtml'])
            ->text($data['contentPlain'])
            ->to('me@shopware.com')
            ->from(new Address($data['senderEmail']));

        $this->mailFactory->expects($this->once())->method('create')->willReturn($email);
        $templateRenderer = $this->createMock(StringTemplateRenderer::class);
        $templateRenderer->expects($this->exactly(4))->method('render')->willReturn('');
        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->expects($this->exactly(4))->method('dispatch')->willReturnOnConsecutiveCalls(
            static::isInstanceOf(MailBeforeValidateEvent::class),
            static::isInstanceOf(MailTemplateRenderContextEvent::class),
            static::isInstanceOf(MailBeforeSentEvent::class),
            static::isInstanceOf(MailSentEvent::class)
        );
        $email = $this->createMailService(
            templateRenderer: $templateRenderer,
            eventDispatcher: $eventDispatcher
        )->send($data, Context::createDefaultContext());

        static::assertInstanceOf(Email::class, $email);
    }

    public function testSendMailDispatchesMailSentEventWithRenderedSubject(): void
    {
        $salesChannelId = Uuid::randomHex();

        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId($salesChannelId);
        $context = Context::createDefaultContext();

        $salesChannelResult = new EntitySearchResult(
            'sales_channel',
            1,
            new SalesChannelCollection([$salesChannel]),
            null,
            new Criteria(),
            $context
        );

        $this->salesChannelRepository->expects($this->once())->method('search')->willReturn($salesChannelResult);

        $data = [
            'recipients' => ['me@shopware.com' => 'me'],
            'senderName' => 'me',
            'senderEmail' => 'me@shopware.com',
            'subject' => 'Your order {{ order.orderNumber }}',
            'contentPlain' => 'Content plain',
            'contentHtml' => 'Content html',
            'salesChannelId' => $salesChannelId,
            'templateId' => 'template-id',
        ];

        $email = (new Mail())->subject('Your order 10001')
            ->html($data['contentHtml'])
            ->text($data['contentPlain'])
            ->to('me@shopware.com')
            ->from(new Address($data['senderEmail']));

        $this->mailFactory->expects($this->once())->method('create')->willReturn($email);

        $templateRenderer = $this->createMock(StringTemplateRenderer::class);
        $templateRenderer->expects($this->exactly(4))->method('render')->willReturnCallback(
            static fn (string $template): string => $template === 'Your order {{ order.orderNumber }}' ? 'Your order 10001' : $template
        );

        $mailSentEvent = null;
        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->expects($this->exactly(4))
            ->method('dispatch')
            ->willReturnCallback(static function (ShopwareEvent $event) use (&$mailSentEvent): ShopwareEvent {
                if ($event instanceof MailSentEvent) {
                    $mailSentEvent = $event;
                }

                return $event;
            });

        $this->createMailService(
            templateRenderer: $templateRenderer,
            eventDispatcher: $eventDispatcher
        )->send($data, Context::createDefaultContext(), ['order' => ['orderNumber' => '10001'], 'eventName' => 'checkout.order.placed']);

        static::assertInstanceOf(MailSentEvent::class, $mailSentEvent);
        static::assertSame('Your order 10001', $mailSentEvent->getSubject());
        static::assertSame('template-id', $mailSentEvent->getTemplateId());
        static::assertSame($salesChannelId, $mailSentEvent->getSalesChannelId());
        static::assertSame('checkout.order.placed', $mailSentEvent->getEventName());
        static::assertSame(['orderNumber' => '10001'], $mailSentEvent->getTemplateData()['order']);
        static::assertSame($email, $mailSentEvent->getMessage());
    }

    public function testSendMailWithRenderingError(): void
    {
        $salesChannelId = Uuid::randomHex();

        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId($salesChannelId);
        $context = Context::createDefaultContext();

        $salesChannelResult = new EntitySearchResult(
            'sales_channel',
            1,
            new SalesChannelCollection([$salesChannel]),
            null,
            new Criteria(),
            $context
        );

        $this->salesChannelRepository->expects($this->once())->method('search')->willReturn($salesChannelResult);

        $data = [
            'recipients' => ['me@shopware.com' => 'me'],
            'senderName' => 'me',
            'senderEmail' => 'me@shopware.com',
            'subject' => 'Test email',
            'contentPlain' => 'Content plain',
            'contentHtml' => 'Content html',
            'salesChannelId' => $salesChannelId,
        ];

        $email = (new Mail())->subject($data['subject'])
            ->html($data['contentHtml'])
            ->text($data['contentPlain'])
            ->to($data['senderEmail'])
            ->from(new Address($data['senderEmail']));

        $this->mailFactory->expects($this->never())->method('create')->willReturn($email);
        $beforeValidateEvent = null;
        $mailErrorEvent = null;

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('log')->with(
            Level::Warning,
            'Could not prepare or send mail.',
            static::callback(static function (array $context): bool {
                static::assertStringNotContainsString('BODY-SECRET', json_encode($context, \JSON_THROW_ON_ERROR));
                static::assertSame(\Exception::class, $context['exceptionClass']);

                return true;
            }),
        );
        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->expects($this->exactly(3))
            ->method('dispatch')
            ->willReturnCallback(static function (ShopwareEvent $event) use (&$beforeValidateEvent, &$mailErrorEvent): MailBeforeValidateEvent|MailTemplateRenderContextEvent|ShopwareEvent {
                if ($event instanceof MailBeforeValidateEvent) {
                    $beforeValidateEvent = $event;

                    return $event;
                }

                if ($event instanceof MailTemplateRenderContextEvent) {
                    return $event;
                }

                $mailErrorEvent = $event;

                return $event;
            });

        $templateRenderer = $this->createMock(StringTemplateRenderer::class);
        $templateRenderer->expects($this->once())->method('render')->willThrowException(new \Exception('cannot render BODY-SECRET'));

        $email = $this->createMailService(
            templateRenderer: $templateRenderer,
            eventDispatcher: $eventDispatcher,
            logger: $logger
        )->send($data, Context::createDefaultContext(), ['sensitive' => true]);

        static::assertNull($email);
        static::assertNotNull($beforeValidateEvent);
        static::assertInstanceOf(MailErrorEvent::class, $mailErrorEvent);
        static::assertSame(Level::Warning, $mailErrorEvent->getLogLevel());
        static::assertNotNull($mailErrorEvent->getMessage());

        $message = 'Could not render Mail-Subject with error message: cannot render BODY-SECRET';

        static::assertSame($message, $mailErrorEvent->getMessage());
        static::assertSame('Test email', $mailErrorEvent->getTemplate());
        static::assertSame([
            'sensitive' => true,
            'salesChannel' => $salesChannel,
            'salesChannelId' => $salesChannelId,
        ], $mailErrorEvent->getTemplateData());
    }

    public function testSendMailWithoutSenderName(): void
    {
        $salesChannelId = Uuid::randomHex();

        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId($salesChannelId);
        $context = Context::createDefaultContext();

        $salesChannelResult = new EntitySearchResult(
            'sales_channel',
            1,
            new SalesChannelCollection([$salesChannel]),
            null,
            new Criteria(),
            $context
        );

        $this->salesChannelRepository->expects($this->once())->method('search')->willReturn($salesChannelResult);

        $data = [
            'recipients' => ['me@shopware.com' => 'me'],
            'subject' => 'Test email',
            'senderName' => null,
            'contentPlain' => 'Content plain',
            'contentHtml' => 'Content html',
            'salesChannelId' => $salesChannelId,
        ];

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('log')->with(Level::Error);
        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->expects($this->exactly(5))->method('dispatch')->willReturnOnConsecutiveCalls(
            static::isInstanceOf(MailBeforeValidateEvent::class),
            static::isInstanceOf(MailTemplateRenderContextEvent::class),
            static::isInstanceOf(MailErrorEvent::class),
            static::isInstanceOf(MailBeforeSentEvent::class),
            static::isInstanceOf(MailSentEvent::class)
        );

        $email = (new Mail())->subject($data['subject'])
            ->html($data['contentHtml'])
            ->text($data['contentPlain'])
            ->to('test@shopware.com')
            ->from(new Address('test@shopware.com'));

        $this->mailFactory->expects($this->once())->method('create')->willReturn($email);

        $email = $this->createMailService(
            eventDispatcher: $eventDispatcher,
            logger: $logger
        )->send($data, Context::createDefaultContext());

        static::assertInstanceOf(Email::class, $email);
    }

    public function testSendMailSkipsExternalMediaAttachmentsWithWarning(): void
    {
        $context = Context::createDefaultContext();
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId(Uuid::randomHex());
        $this->salesChannelRepository->expects($this->once())->method('search')->willReturn(new EntitySearchResult(
            'sales_channel',
            1,
            new SalesChannelCollection([$salesChannel]),
            null,
            new Criteria(),
            $context
        ));

        $externalMedia = new MediaEntity();
        $externalMedia->setId(Uuid::randomHex());
        $externalMedia->setPath('https://cdn.example.com/../../victim.txt');
        $localMedia = new MediaEntity();
        $localMedia->setId(Uuid::randomHex());
        $localMedia->setPath('media/ab/cd/brochure.pdf');

        $mediaRepository = static::createStub(EntityRepository::class);
        $mediaRepository->method('search')->willReturn(new EntitySearchResult(
            'media',
            2,
            new MediaCollection([$externalMedia, $localMedia]),
            null,
            new Criteria(),
            $context
        ));

        $this->templateRenderer->method('render')->willReturn('rendered');
        $this->mailFactory->expects($this->once())->method('create')
            ->with(static::anything(), static::anything(), static::anything(), static::anything(), ['media/ab/cd/brochure.pdf'])
            ->willReturn((new Email())->text('rendered'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('log')->with(
            Level::Warning,
            \sprintf('Media "%s" has an external URL and cannot be attached to a mail, skipping this attachment', $externalMedia->getId())
        );

        $this->createMailService(logger: $logger, mediaRepository: $mediaRepository)->send([
            'recipients' => ['customer@example.com' => 'Customer'],
            'senderName' => 'me',
            'senderEmail' => 'me@shopware.com',
            'subject' => 'Your files',
            'contentPlain' => 'Attached',
            'contentHtml' => 'Attached',
            'salesChannelId' => $salesChannel->getId(),
            'mediaIds' => [$externalMedia->getId(), $localMedia->getId()],
        ], $context);
    }

    public function testMailSenderExceptionIsHandled(): void
    {
        $salesChannelId = Uuid::randomHex();

        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId($salesChannelId);
        $context = Context::createDefaultContext();

        $salesChannelResult = new EntitySearchResult(
            'sales_channel',
            1,
            new SalesChannelCollection([$salesChannel]),
            null,
            new Criteria(),
            $context
        );

        $this->salesChannelRepository->expects($this->once())->method('search')->willReturn($salesChannelResult);

        $data = [
            'recipients' => ['me@shopware.com' => 'me'],
            'senderName' => 'me',
            'senderEmail' => 'me@shopware.com',
            'subject' => 'Test email',
            'contentPlain' => 'Content plain',
            'contentHtml' => 'Content html',
            'salesChannelId' => $salesChannelId,
        ];

        $email = (new Mail())->subject($data['subject'])
            ->html($data['contentHtml'])
            ->text($data['contentPlain'])
            ->to('me@shopware.com')
            ->from(new Address($data['senderEmail']));

        $this->mailFactory->expects($this->once())->method('create')->willReturn($email);
        $templateRenderer = $this->createMock(StringTemplateRenderer::class);
        $templateRenderer->expects($this->exactly(4))->method('render')->willReturn('');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('log')->with(Level::Error);

        $beforeValidateEvent = null;
        $mailErrorEvent = null;

        $this->eventDispatcher
            ->method('dispatch')
            ->willReturnCallback(static function (ShopwareEvent $event) use (&$beforeValidateEvent, &$mailErrorEvent): MailBeforeValidateEvent|ShopwareEvent {
                if ($event instanceof MailBeforeValidateEvent) {
                    $beforeValidateEvent = $event;

                    return $event;
                }

                if ($event instanceof MailErrorEvent) {
                    $mailErrorEvent = $event;
                }

                return $event;
            });

        $mailSender = $this->createMock(AbstractMailSender::class);
        $mailSender->expects($this->once())->method('send')->willThrowException(new \Exception('Mail sending failed'));

        $email = $this->createMailService(
            templateRenderer: $templateRenderer,
            mailSender: $mailSender,
            logger: $logger
        )->send($data, Context::createDefaultContext());

        static::assertNull($email);
        static::assertNotNull($beforeValidateEvent);
        static::assertInstanceOf(MailErrorEvent::class, $mailErrorEvent);
        static::assertSame(Level::Error, $mailErrorEvent->getLogLevel());
        static::assertNotNull($mailErrorEvent->getMessage());
        static::assertSame('Could not send mail with error message: Mail sending failed', $mailErrorEvent->getMessage());
        static::assertSame('Content html', $mailErrorEvent->getTemplate());
        static::assertSame([], $mailErrorEvent->getTemplateData());
        static::assertNotNull($mailErrorEvent->getData());
        static::assertSame('Content html', $mailErrorEvent->getData()['contentHtml']);
        static::assertInstanceOf(Email::class, $mailErrorEvent->getMail());
    }

    #[DataProvider('mailSensitivityProvider')]
    public function testMailInTestModeHasNoEmptyHeaders(string $eventName, bool $explicitlySensitive, bool $expectedSensitive, bool $factorySensitive = false): void
    {
        $salesChannelId = Uuid::randomHex();

        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId($salesChannelId);
        $context = Context::createDefaultContext();

        $salesChannelResult = new EntitySearchResult(
            'sales_channel',
            1,
            new SalesChannelCollection([$salesChannel]),
            null,
            new Criteria(),
            $context
        );

        $this->salesChannelRepository->expects($this->once())->method('search')->willReturn($salesChannelResult);

        $data = [
            'testMode' => true,
            'sensitive' => $explicitlySensitive,
            'recipients' => ['me@shopware.com' => 'me'],
            'senderName' => 'me',
            'senderEmail' => 'me@shopware.com',
            'subject' => 'Test email',
            'contentPlain' => 'Content plain',
            'contentHtml' => 'Content html',
            'salesChannelId' => $salesChannelId,
        ];

        $templateData = [
            'eventName' => $eventName,
        ];

        $email = (new Mail())->subject($data['subject'])
            ->setSensitive($factorySensitive)
            ->html($data['contentHtml'])
            ->text($data['contentPlain'])
            ->to('me@shopware.com')
            ->from(new Address($data['senderEmail']));

        $this->mailFactory->expects($this->once())->method('create')->willReturn($email);
        $templateRenderer = $this->createMock(StringTemplateRenderer::class);
        $templateRenderer->expects($this->exactly(4))->method('render')->willReturn('');
        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->expects($this->exactly(4))->method('dispatch')->willReturnOnConsecutiveCalls(
            static::isInstanceOf(MailBeforeValidateEvent::class),
            static::isInstanceOf(MailTemplateRenderContextEvent::class),
            static::isInstanceOf(MailBeforeSentEvent::class),
            static::isInstanceOf(MailSentEvent::class)
        );
        $languageLocaleCodeProvider = $this->createMock(LanguageLocaleCodeProvider::class);
        $languageLocaleCodeProvider->expects($this->exactly(2))->method('getLocaleForLanguageId')->willReturn('en-GB');

        $email = $this->createMailService(
            templateRenderer: $templateRenderer,
            eventDispatcher: $eventDispatcher,
            languageLocaleCodeProvider: $languageLocaleCodeProvider
        )->send($data, Context::createDefaultContext(), $templateData);

        static::assertInstanceOf(Mail::class, $email);
        static::assertSame($expectedSensitive, $email->isSensitive());
        $headers = $email->getHeaders();
        static::assertSame(Defaults::LANGUAGE_SYSTEM, $headers->get('X-Shopware-Language-Id')?->getBody());
        static::assertSame($salesChannelId, $headers->get('X-Shopware-Sales-Channel-Id')?->getBody());
        static::assertSame($eventName, $headers->get('X-Shopware-Event-Name')?->getBody());
        static::assertFalse($headers->has('X-Shopware-Sensitive'));

        // check that no header is empty (e.g., Amazon SES doesn't like that)
        foreach ($headers->all() as $header) {
            static::assertInstanceOf(HeaderInterface::class, $header);
            static::assertNotSame('', $header->getBodyAsString(), 'mail header ' . $header->getName() . ' should not be empty');
        }
    }

    /**
     * @return \Generator<string, array{0: string, 1: bool, 2: bool, 3?: bool}>
     */
    public static function mailSensitivityProvider(): \Generator
    {
        yield 'ordinary mail is not marked sensitive' => ['checkout.order.placed', false, false];
        yield 'admin recovery forwards sensitivity' => ['user.recovery.request', true, true];
        yield 'customer recovery forwards sensitivity' => ['customer.recovery.request', true, true];
        yield 'other mail can opt in' => ['checkout.order.placed', true, true];
        yield 'factory sensitivity is preserved' => ['checkout.order.placed', false, true, true];
    }

    public function testSendInjectsSalesChannelIntoTranslatorOnlyWhileRendering(): void
    {
        $context = Context::createDefaultContext();
        $salesChannelId = Uuid::randomHex();
        $calls = [];

        $this->salesChannelRepository->expects($this->once())
            ->method('search')
            ->willReturn($this->createSalesChannelResult($salesChannelId, $context));

        $this->mailFactory->expects($this->once())->method('create')->willReturn($this->createEmail());

        $languageLocaleCodeProvider = static::createStub(LanguageLocaleCodeProvider::class);
        $languageLocaleCodeProvider->method('getLocaleForLanguageId')->willReturn('de-DE');

        $translator = $this->createMock(AbstractTranslator::class);
        $translator->expects($this->once())
            ->method('injectSettings')
            ->with($salesChannelId, Defaults::LANGUAGE_SYSTEM, 'de-DE', $context)
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'inject';
            });

        $translator->expects($this->once())
            ->method('resetInjection')
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'reset';
            });

        $templateRenderer = $this->createMock(StringTemplateRenderer::class);
        $templateRenderer->expects($this->exactly(4))
            ->method('render')
            ->willReturnCallback(static function () use (&$calls): string {
                $calls[] = 'render';

                return 'rendered';
            });

        $mailSender = $this->createMock(AbstractMailSender::class);
        $mailSender->expects($this->once())
            ->method('send')
            ->willReturnCallback(static function () use (&$calls): void {
                $calls[] = 'send';
            });

        $this->createMailService(
            templateRenderer: $templateRenderer,
            mailSender: $mailSender,
            languageLocaleCodeProvider: $languageLocaleCodeProvider,
            translator: $translator,
        )->send($this->createMailData($salesChannelId), $context);

        static::assertSame(['inject', 'render', 'render', 'render', 'render', 'reset', 'send'], $calls);
    }

    public function testSendResetsTranslatorWhenBuildingTheMailFails(): void
    {
        $context = Context::createDefaultContext();
        $salesChannelId = Uuid::randomHex();
        $exception = new \RuntimeException('Mail could not be built');

        $this->salesChannelRepository->expects($this->once())
            ->method('search')
            ->willReturn($this->createSalesChannelResult($salesChannelId, $context));

        $this->mailFactory->expects($this->once())->method('create')->willThrowException($exception);

        $translator = $this->createMock(AbstractTranslator::class);
        $translator->expects($this->once())->method('injectSettings');
        $translator->expects($this->once())->method('resetInjection');

        $this->expectExceptionObject($exception);

        $this->createMailService(translator: $translator)->send($this->createMailData($salesChannelId), $context);
    }

    public function testSendResetsTranslatorWhenInjectingTheSettingsFails(): void
    {
        $context = Context::createDefaultContext();
        $salesChannelId = Uuid::randomHex();
        $exception = new \RuntimeException('Snippet set could not be resolved');

        $this->salesChannelRepository->expects($this->once())
            ->method('search')
            ->willReturn($this->createSalesChannelResult($salesChannelId, $context));

        $this->mailFactory->expects($this->never())->method('create');

        $translator = $this->createMock(AbstractTranslator::class);
        $translator->expects($this->once())->method('injectSettings')->willThrowException($exception);
        $translator->expects($this->once())->method('resetInjection');

        $this->expectExceptionObject($exception);

        $this->createMailService(translator: $translator)->send($this->createMailData($salesChannelId), $context);
    }

    public function testSendDoesNotInjectTranslatorWithoutSalesChannel(): void
    {
        $this->salesChannelRepository->expects($this->never())->method('search');
        $this->mailFactory->expects($this->once())->method('create')->willReturn($this->createEmail());

        $translator = $this->createMock(AbstractTranslator::class);
        $translator->expects($this->never())->method('injectSettings');
        $translator->expects($this->never())->method('resetInjection');

        $this->createMailService(translator: $translator)->send($this->createMailData(null), Context::createDefaultContext());
    }

    public function testSendKeepsTranslatorSettingsThatAreAlreadyConfigured(): void
    {
        $context = Context::createDefaultContext();
        $salesChannelId = Uuid::randomHex();

        $this->salesChannelRepository->expects($this->once())
            ->method('search')
            ->willReturn($this->createSalesChannelResult($salesChannelId, $context));

        $this->mailFactory->expects($this->once())->method('create')->willReturn($this->createEmail());

        $translator = $this->createMock(AbstractTranslator::class);
        $translator->method('getSnippetSetId')->willReturn('snippet-set-id');
        $translator->expects($this->never())->method('injectSettings');
        $translator->expects($this->never())->method('resetInjection');

        $this->createMailService(translator: $translator)->send($this->createMailData($salesChannelId), $context);
    }

    /**
     * @return EntitySearchResult<SalesChannelCollection>
     */
    private function createSalesChannelResult(string $salesChannelId, Context $context): EntitySearchResult
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId($salesChannelId);

        return new EntitySearchResult(
            'sales_channel',
            1,
            new SalesChannelCollection([$salesChannel]),
            null,
            new Criteria(),
            $context
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function createMailData(?string $salesChannelId): array
    {
        return array_filter([
            'recipients' => ['me@shopware.com' => 'me'],
            'senderName' => 'me',
            'senderEmail' => 'me@shopware.com',
            'subject' => 'Test email',
            'contentPlain' => 'Content plain',
            'contentHtml' => 'Content html',
            'salesChannelId' => $salesChannelId,
        ]);
    }

    private function createEmail(): Email
    {
        return (new Mail())->subject('Test email')
            ->html('Content html')
            ->text('Content plain')
            ->to('me@shopware.com')
            ->from(new Address('me@shopware.com'));
    }

    /**
     * @param EntityRepository<MediaCollection>|null $mediaRepository
     */
    private function createMailService(
        ?StringTemplateRenderer $templateRenderer = null,
        ?AbstractMailSender $mailSender = null,
        ?EventDispatcherInterface $eventDispatcher = null,
        ?LoggerInterface $logger = null,
        ?LanguageLocaleCodeProvider $languageLocaleCodeProvider = null,
        ?AbstractTranslator $translator = null,
        ?EntityRepository $mediaRepository = null,
    ): MailService {
        $mailMetrics = static::createStub(MailMetricsInstrumentor::class);
        $mailMetrics->method('measureSend')->willReturnCallback(
            static fn (?string $eventName, \Closure $send) => $send()
        );

        return new MailService(
            static::createStub(DataValidator::class),
            $templateRenderer ?? $this->templateRenderer,
            $this->mailFactory,
            $mailSender ?? $this->mailSender,
            $mediaRepository ?? static::createStub(EntityRepository::class),
            $this->salesChannelRepository,
            static::createStub(SystemConfigService::class),
            $eventDispatcher ?? $this->eventDispatcher,
            $logger ?? $this->logger,
            $languageLocaleCodeProvider ?? $this->languageLocaleCodeProvider,
            new MailTemplateContentBuilder(),
            $mailMetrics,
            $translator ?? static::createStub(AbstractTranslator::class),
        );
    }
}
