<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Content\Mail\Service;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Content\Mail\Service\AbstractMailSender;
use Shopware\Core\Content\Mail\Service\MailFactory;
use Shopware\Core\Content\Mail\Service\MailService;
use Shopware\Core\Content\Mail\Telemetry\MailMetricsInstrumentor;
use Shopware\Core\Content\MailTemplate\Service\Event\MailBeforeValidateEvent;
use Shopware\Core\Content\MailTemplate\Service\Event\MailTemplateRenderContextEvent;
use Shopware\Core\Content\MailTemplate\Service\MailTemplateContentBuilder;
use Shopware\Core\Framework\Adapter\Translation\AbstractTranslator;
use Shopware\Core\Framework\Adapter\Translation\Translator;
use Shopware\Core\Framework\Adapter\Twig\StringTemplateRenderer;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\SalesChannelApiTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataValidator;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException;
use Shopware\Core\System\Locale\LanguageLocaleCodeProvider;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\Integration\EventDispatcher\EventHookDispatcher;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Mime\Email;
use Twig\Environment;

/**
 * @internal
 */
#[Package('after-sales')]
class MailServiceTest extends TestCase
{
    use IntegrationTestBehaviour;
    use SalesChannelApiTestBehaviour;

    public function testThrowSalesChannelNotFound(): void
    {
        $salesChannelId = Uuid::randomHex();

        $this->expectException(ConstraintViolationException::class);

        $data = [
            'recipients' => ['foo@bar.de' => null],
            'salesChannelId' => $salesChannelId,
            'subject' => 'test',
            'senderName' => 'test',
            'contentHtml' => 'test',
            'contentPlain' => 'test',
        ];

        $this->getContainer()->get(MailService::class)->send($data, Context::createDefaultContext());
    }

    public function testPluginsCanExtendMailData(): void
    {
        $renderer = clone static::getContainer()->get(StringTemplateRenderer::class);
        $property = new \ReflectionProperty(StringTemplateRenderer::class, 'twig');

        $twig = $property->getValue($renderer);
        \assert($twig instanceof Environment);
        $environment = new TestEnvironment($twig->getLoader());
        $property->setValue($renderer, $environment);

        $mailService = new MailService(
            static::getContainer()->get(DataValidator::class),
            $renderer,
            static::getContainer()->get(MailFactory::class),
            static::createStub(AbstractMailSender::class),
            static::createStub(EntityRepository::class),
            static::getContainer()->get('sales_channel.repository'),
            static::getContainer()->get(SystemConfigService::class),
            static::getContainer()->get('event_dispatcher'),
            static::createStub(LoggerInterface::class),
            static::createStub(LanguageLocaleCodeProvider::class),
            static::getContainer()->get(MailTemplateContentBuilder::class),
            static::getContainer()->get(MailMetricsInstrumentor::class),
            static::createStub(AbstractTranslator::class),
        );
        $data = [
            'senderName' => 'Foo & Bar',
            'recipients' => ['baz@example.com' => 'Baz'],
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
            'contentHtml' => '<h1>Test</h1>',
            'contentPlain' => 'Test',
            'subject' => 'Test subject & content',
        ];

        EventHookDispatcher::fromContainer(static::getContainer())->on(
            MailBeforeValidateEvent::class,
            static function (MailBeforeValidateEvent $event): void {
                $event->setTemplateData(
                    [...$event->getTemplateData(), ...['plugin-value' => true]]
                );
            }
        );

        $mailService->send($data, Context::createDefaultContext());

        static::assertArrayHasKey(0, $environment->getCalls());
        $first = $environment->getCalls()[0];
        static::assertArrayHasKey('data', $first);
        static::assertArrayHasKey('plugin-value', $first['data']);
    }

    /**
     * @return iterable<string, mixed[]>
     */
    public static function senderEmailDataProvider(): iterable
    {
        yield 'basic sender is used when no config or mail data sender exists' => ['basic@example.com', 'basic@example.com', null, null];
        yield 'configured sender is used when basic sender is missing' => ['config@example.com', null, 'config@example.com', null];
        yield 'basic sender has priority over configured sender' => ['basic@example.com', 'basic@example.com', 'config@example.com', null];
        yield 'mail data sender has priority over basic and configured sender' => ['data@example.com', 'basic@example.com', 'config@example.com', 'data@example.com'];
        yield 'mail data sender has priority over basic sender' => ['data@example.com', 'basic@example.com', null, 'data@example.com'];
        yield 'mail data sender has priority over configured sender' => ['data@example.com', null, 'config@example.com', 'data@example.com'];
    }

    #[DataProvider('senderEmailDataProvider')]
    public function testEmailSender(string $expected, ?string $basicInformationEmail = null, ?string $configSender = null, ?string $dataSenderEmail = null): void
    {
        static::getContainer()
            ->get(Connection::class)
            ->executeStatement('DELETE FROM system_config WHERE configuration_key  IN ("core.mailerSettings.senderAddress", "core.basicInformation.email")');

        $systemConfig = static::getContainer()->get(SystemConfigService::class);
        if ($configSender !== null) {
            $systemConfig->set('core.mailerSettings.senderAddress', $configSender);
        }
        if ($basicInformationEmail !== null) {
            $systemConfig->set('core.basicInformation.email', $basicInformationEmail);
        }

        $languageLocaleProvider = static::createStub(LanguageLocaleCodeProvider::class);
        $languageLocaleProvider
            ->method('getLocaleForLanguageId')
            ->willReturn('en-GB');

        $mailSender = $this->createMock(AbstractMailSender::class);
        $mailService = new MailService(
            static::getContainer()->get(DataValidator::class),
            static::getContainer()->get(StringTemplateRenderer::class),
            static::getContainer()->get(MailFactory::class),
            $mailSender,
            static::createStub(EntityRepository::class),
            static::getContainer()->get('sales_channel.repository'),
            $systemConfig,
            static::createStub(EventDispatcher::class),
            static::createStub(LoggerInterface::class),
            $languageLocaleProvider,
            static::getContainer()->get(MailTemplateContentBuilder::class),
            static::getContainer()->get(MailMetricsInstrumentor::class),
            static::createStub(AbstractTranslator::class),
        );

        $salesChannel = $this->createSalesChannel();

        $data = [
            'senderName' => 'Foo & Bar',
            'recipients' => ['baz@example.com' => 'Baz'],
            'salesChannelId' => $salesChannel['id'],
            'contentHtml' => '<h1>Test</h1>',
            'contentPlain' => 'Test',
            'subject' => 'Test subject & content',
        ];
        if ($dataSenderEmail !== null) {
            $data['senderMail'] = $dataSenderEmail;
        }

        $mailSender->expects($this->once())
            ->method('send')
            ->with(static::callback(function (Email $mail) use ($expected, $data): bool {
                $from = $mail->getFrom();
                $this->assertSame($data['senderName'], $from[0]->getName());
                $this->assertSame($data['subject'], $mail->getSubject());
                $this->assertCount(1, $from);
                $this->assertSame($data['senderMail'] ?? $expected, $from[0]->getAddress());

                $this->assertSame('en-GB', $mail->getHeaders()->get('Content-Language')?->getBodyAsString());

                return true;
            }));
        $mailService->send($data, Context::createDefaultContext());
    }

    public function testItAllowsManipulationOfDataInBeforeValidateEvent(): void
    {
        $eventDispatcher = new EventDispatcher();
        $eventDispatcher->addListener(MailBeforeValidateEvent::class, static function (MailBeforeValidateEvent $event): void {
            $data = $event->getData();
            $data['senderEmail'] = 'test@email.com';

            $event->setData($data);
        });
        $mailSender = $this->createMock(AbstractMailSender::class);
        $mailService = new MailService(
            static::getContainer()->get(DataValidator::class),
            static::createStub(StringTemplateRenderer::class),
            static::getContainer()->get(MailFactory::class),
            $mailSender,
            static::createStub(EntityRepository::class),
            static::getContainer()->get('sales_channel.repository'),
            static::getContainer()->get(SystemConfigService::class),
            $eventDispatcher,
            static::createStub(LoggerInterface::class),
            static::createStub(LanguageLocaleCodeProvider::class),
            static::getContainer()->get(MailTemplateContentBuilder::class),
            static::getContainer()->get(MailMetricsInstrumentor::class),
            static::createStub(AbstractTranslator::class),
        );

        $salesChannel = $this->createSalesChannel();

        $data = [
            'senderName' => 'Foo Bar',
            'recipients' => ['baz@example.com' => 'Baz'],
            'salesChannelId' => $salesChannel['id'],
            'contentHtml' => '<h1>Test</h1>',
            'contentPlain' => 'Test',
            'subject' => 'Test subject',
        ];

        $mailSender->expects($this->once())
            ->method('send')
            ->with(static::callback(function (Email $mail): bool {
                $from = $mail->getFrom();
                $this->assertCount(1, $from);
                $this->assertSame('test@email.com', $from[0]->getAddress());

                return true;
            }));
        $mailService->send($data, Context::createDefaultContext());
    }

    public function testMailSendingInTestMode(): void
    {
        $mailSender = $this->createMock(AbstractMailSender::class);
        $templateRenderer = static::createStub(StringTemplateRenderer::class);
        $mailService = new MailService(
            $this->getContainer()->get(DataValidator::class),
            $templateRenderer,
            static::getContainer()->get(MailFactory::class),
            $mailSender,
            static::createStub(EntityRepository::class),
            static::getContainer()->get('sales_channel.repository'),
            static::getContainer()->get(SystemConfigService::class),
            static::createStub(EventDispatcher::class),
            static::createStub(LoggerInterface::class),
            static::createStub(LanguageLocaleCodeProvider::class),
            static::getContainer()->get(MailTemplateContentBuilder::class),
            static::getContainer()->get(MailMetricsInstrumentor::class),
            static::createStub(AbstractTranslator::class),
        );

        $salesChannel = $this->createSalesChannel();

        $data = [
            'senderName' => 'Foo Bar',
            'recipients' => ['baz@example.com' => 'Baz'],
            'salesChannelId' => $salesChannel['id'],
            'contentHtml' => '<span>Test</span>',
            'contentPlain' => 'Test',
            'subject' => 'Test subject',
            'testMode' => true,
        ];

        $templateData = [
            'salesChannel' => [],
            'order' => [
                'deepLinkCode' => 'home',
            ],
            'eventName' => 'state_enter.order_transaction.state.paid',
        ];

        $context = Context::createDefaultContext();

        $mailSender->expects($this->once())
            ->method('send')
            ->with(static::callback(function (Email $mail) use ($salesChannel, $context): bool {
                $from = $mail->getFrom();
                $this->assertCount(1, $from);

                $this->assertNotNull($mail->getHeaders()->get('X-Shopware-Event-Name'));
                $this->assertNotNull($mail->getHeaders()->get('X-Shopware-Sales-Channel-Id'));
                $this->assertNotNull($mail->getHeaders()->get('X-Shopware-Language-Id'));

                $salesChannelIdHeader = $mail->getHeaders()->get('X-Shopware-Sales-Channel-Id');
                $this->assertSame($salesChannel['id'], $salesChannelIdHeader->getBodyAsString());

                $languageIdHeader = $mail->getHeaders()->get('X-Shopware-Language-Id');
                $this->assertSame($context->getLanguageId(), $languageIdHeader->getBodyAsString());

                return true;
            }));
        $mailService->send($data, $context, $templateData);
    }

    public function testHtmlEscaping(): void
    {
        $mailSender = static::createStub(AbstractMailSender::class);
        $mailService = new MailService(
            static::getContainer()->get(DataValidator::class),
            static::getContainer()->get(StringTemplateRenderer::class),
            static::getContainer()->get(MailFactory::class),
            $mailSender,
            static::createStub(EntityRepository::class),
            static::getContainer()->get('sales_channel.repository'),
            static::getContainer()->get(SystemConfigService::class),
            static::createStub(EventDispatcher::class),
            static::createStub(LoggerInterface::class),
            static::createStub(LanguageLocaleCodeProvider::class),
            static::getContainer()->get(MailTemplateContentBuilder::class),
            static::getContainer()->get(MailMetricsInstrumentor::class),
            static::createStub(AbstractTranslator::class),
        );

        $salesChannel = $this->createSalesChannel();

        $data = [
            'senderName' => 'Foo & Bar',
            'recipients' => ['baz@example.com' => 'Baz'],
            'salesChannelId' => $salesChannel['id'],
            'contentHtml' => '<a href="{{ url }}">{{ text }}</a>',
            'contentPlain' => '{{ text }} {{ url }}',
            'subject' => 'Test',
            'senderEmail' => 'test@example.com',
        ];

        $mail = $mailService->send($data, Context::createDefaultContext(), [
            'text' => '<foobar>',
            'url' => 'http://example.com/?foo&bar=baz',
        ]);

        static::assertInstanceOf(Email::class, $mail);
        static::assertSame('<a href="http://example.com/?foo&amp;bar=baz">&lt;foobar&gt;</a>', $mail->getHtmlBody());
        static::assertSame('<foobar> http://example.com/?foo&bar=baz', $mail->getTextBody());
    }

    public function testTheSubjectOfAMailAboutATestOrderIsMarked(): void
    {
        $mailService = new MailService(
            static::getContainer()->get(DataValidator::class),
            static::getContainer()->get(StringTemplateRenderer::class),
            static::getContainer()->get(MailFactory::class),
            static::createStub(AbstractMailSender::class),
            static::createStub(EntityRepository::class),
            static::getContainer()->get('sales_channel.repository'),
            static::getContainer()->get(SystemConfigService::class),
            static::getContainer()->get('event_dispatcher'),
            static::createStub(LoggerInterface::class),
            static::createStub(LanguageLocaleCodeProvider::class),
            static::getContainer()->get(MailTemplateContentBuilder::class),
            static::getContainer()->get(MailMetricsInstrumentor::class),
            static::createStub(AbstractTranslator::class),
        );

        $order = new OrderEntity();
        $order->setOrderNumber('10001');
        $order->setIsTest(true);

        $mail = $mailService->send([
            'senderName' => 'Shop',
            'recipients' => ['baz@example.com' => 'Baz'],
            'salesChannelId' => $this->createSalesChannel()['id'],
            'contentHtml' => '<p>Thank you</p>',
            'contentPlain' => 'Thank you',
            'subject' => 'Your order {{ order.orderNumber }}',
            'senderEmail' => 'shop@example.com',
        ], Context::createDefaultContext(), ['order' => $order]);

        static::assertInstanceOf(Email::class, $mail);
        static::assertSame('[TEST] Your order 10001', $mail->getSubject());
    }

    public function testTranslatorIsConfiguredForTheSalesChannelOnlyWhileRendering(): void
    {
        $translator = static::getContainer()->get(Translator::class);

        $mailSender = $this->createMock(AbstractMailSender::class);
        $mailSender->expects($this->once())->method('send');

        $mailService = new MailService(
            static::getContainer()->get(DataValidator::class),
            static::getContainer()->get(StringTemplateRenderer::class),
            static::getContainer()->get(MailFactory::class),
            $mailSender,
            static::createStub(EntityRepository::class),
            static::getContainer()->get('sales_channel.repository'),
            static::getContainer()->get(SystemConfigService::class),
            static::getContainer()->get('event_dispatcher'),
            static::createStub(LoggerInterface::class),
            static::getContainer()->get(LanguageLocaleCodeProvider::class),
            static::getContainer()->get(MailTemplateContentBuilder::class),
            static::getContainer()->get(MailMetricsInstrumentor::class),
            $translator,
        );

        $snippetSetIdWhileRendering = null;
        EventHookDispatcher::fromContainer(static::getContainer())->on(
            MailTemplateRenderContextEvent::class,
            static function () use ($translator, &$snippetSetIdWhileRendering): void {
                $snippetSetIdWhileRendering = $translator->getSnippetSetId();
            }
        );

        $mailService->send([
            'senderName' => 'Shopware',
            'senderEmail' => 'test@example.com',
            'recipients' => ['baz@example.com' => 'Baz'],
            'salesChannelId' => TestDefaults::SALES_CHANNEL,
            'contentHtml' => '<h1>Test</h1>',
            'contentPlain' => 'Test',
            'subject' => 'Test',
        ], Context::createDefaultContext());

        static::assertNotNull($snippetSetIdWhileRendering);
        static::assertNull($translator->getSnippetSetId());
    }
}

/**
 * @internal
 */
class TestEnvironment extends Environment
{
    /**
     * @var array<int, mixed[]>
     */
    private array $calls = [];

    /**
     * @param mixed[] $context
     */
    public function render($name, array $context = []): string
    {
        $this->calls[] = ['source' => $name, 'data' => $context];

        return parent::render($name, $context);
    }

    /**
     * @return array<int, mixed[]>
     */
    public function getCalls(): array
    {
        return $this->calls;
    }
}
