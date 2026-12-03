<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Mail\Service;

use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Content\Mail\MailException;
use Shopware\Core\Content\Mail\Message\SendMailMessage;
use Shopware\Core\Content\Mail\Service\Mail;
use Shopware\Core\Content\Mail\Service\MailSender;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\ArrayStruct;
use Shopware\Core\Framework\Util\DryRunScope;
use Shopware\Core\Maintenance\Staging\Event\SetupStagingEvent;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\TextPart;

/**
 * @internal
 */
#[Package('after-sales')]
#[CoversClass(MailSender::class)]
class MailSenderTest extends TestCase
{
    public function testSendMail(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $messageBus = static::createStub(MessageBusInterface::class);
        $fileSystem = static::createStub(FilesystemOperator::class);
        $configService = $this->createMock(SystemConfigService::class);
        $configService->expects($this->once())->method('getBool')->with(SetupStagingEvent::CONFIG_FLAG)->willReturn(false);
        $configService->expects($this->once())->method('get')->with(MailSender::DISABLE_MAIL_DELIVERY)->willReturn(false);
        $mailSender = new MailSender(
            $mailer,
            $fileSystem,
            $configService,
            0,
            static::createStub(LoggerInterface::class),
            0,
            $messageBus,
            false,
        );
        $mail = new Email();

        $mailer
            ->expects($this->once())
            ->method('send')
            ->with($mail);

        $mailSender->send($mail);
    }

    public function testSendMailInDryRunSendsNothing(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects($this->never())->method('send');

        $mailSender = new MailSender(
            $mailer,
            static::createStub(FilesystemOperator::class),
            static::createStub(SystemConfigService::class),
            0,
            static::createStub(LoggerInterface::class),
            0,
            null,
            false,
        );

        DryRunScope::run(Context::createDefaultContext(), static function () use ($mailSender): void {
            $mailSender->send(new Email());
        });
    }

    public function testSendMailWithoutMessageBus(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $fileSystem = static::createStub(FilesystemOperator::class);
        $configService = $this->createMock(SystemConfigService::class);
        $configService->expects($this->once())->method('getBool')->with(SetupStagingEvent::CONFIG_FLAG)->willReturn(false);
        $configService->expects($this->once())->method('get')->with(MailSender::DISABLE_MAIL_DELIVERY)->willReturn(false);
        $mailSender = new MailSender(
            $mailer,
            $fileSystem,
            $configService,
            0,
            static::createStub(LoggerInterface::class),
            0,
            null,
            false,
        );
        $mail = new Email();

        $mailer
            ->expects($this->once())
            ->method('send')
            ->with($mail);

        $mailSender->send($mail);
    }

    public function testSendLargeMail(): void
    {
        $mailer = static::createStub(MailerInterface::class);
        $messageBus = $this->createMock(MessageBusInterface::class);
        $fileSystem = $this->createMock(FilesystemOperator::class);
        $configService = $this->createMock(SystemConfigService::class);
        $configService->expects($this->once())->method('getBool')->with(SetupStagingEvent::CONFIG_FLAG)->willReturn(false);
        $configService->expects($this->once())->method('get')->with(MailSender::DISABLE_MAIL_DELIVERY)->willReturn(false);
        $maxMessageSizeKiB = 1024;
        $mailSender = new MailSender(
            $mailer,
            $fileSystem,
            $configService,
            0,
            static::createStub(LoggerInterface::class),
            $maxMessageSizeKiB,
            $messageBus,
            false,
        );
        static::assertIsInt($maxMessageSizeKiB);
        $text = str_repeat('a', $maxMessageSizeKiB * 1024);
        $mail = new Email(null, new TextPart($text));

        $testStruct = new ArrayStruct();

        $fileSystem
            ->expects($this->once())
            ->method('write')
            ->willReturnCallback(static function ($path, $content) use ($mail, $testStruct): void {
                static::assertStringStartsWith('mail-data/', $path);
                static::assertSame(serialize($mail), $content);
                $testStruct->set('mailDataPath', $path);
            });

        $messageBus
            ->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(static function ($message) use ($testStruct): Envelope {
                static::assertInstanceOf(SendMailMessage::class, $message);
                static::assertSame($testStruct->get('mailDataPath'), $message->mailDataPath);

                return new Envelope($message);
            });

        $mailSender->send($mail);
    }

    #[DataProvider('disabledMailSensitivity')]
    public function testSendMailWithDisabledDelivery(bool $sensitive, bool $shopwareMail = true): void
    {
        $mailer = static::createStub(MailerInterface::class);
        $messageBus = $this->createMock(MessageBusInterface::class);
        $fileSystem = $this->createMock(FilesystemOperator::class);
        $configService = $this->createMock(SystemConfigService::class);
        $configService->expects($this->once())->method('getBool')->with(SetupStagingEvent::CONFIG_FLAG)->willReturn(false);
        $configService->expects($this->once())->method('get')->with(MailSender::DISABLE_MAIL_DELIVERY)->willReturn(true);
        $logger = $this->createMock(LoggerInterface::class);
        $mailSender = new MailSender($mailer, $fileSystem, $configService, 0, $logger, 0, $messageBus, false);
        $mail = ($shopwareMail ? new Mail() : new Email())->subject('Recovery')->to('customer@example.com')->text('BODY-SECRET')->html('BODY-SECRET');
        if ($mail instanceof Mail) {
            $mail->setSensitive($sensitive);
        }
        $expected = ['subject' => 'Recovery', 'receiver' => 'customer@example.com'];
        if (!$sensitive) {
            $expected['content'] = 'BODY-SECRET';
        }

        $logger->expects($this->once())
            ->method('info')->with('Tried to send mail but delivery is disabled.', $expected);

        $fileSystem
            ->expects($this->never())
            ->method('write');

        $messageBus
            ->expects($this->never())
            ->method('dispatch');

        $mailSender->send($mail);
    }

    /**
     * @return \Generator<string, array{0: bool, 1?: bool}>
     */
    public static function disabledMailSensitivity(): \Generator
    {
        yield 'sensitive mail omits content' => [true];
        yield 'non-Shopware mail omits content' => [true, false];
        yield 'ordinary mail keeps content' => [false];
    }

    public function testSendMailWithDisabledDeliveryInStagingMode(): void
    {
        $mailer = static::createStub(MailerInterface::class);
        $messageBus = $this->createMock(MessageBusInterface::class);
        $fileSystem = $this->createMock(FilesystemOperator::class);
        $configService = $this->createMock(SystemConfigService::class);
        $configService->expects($this->once())->method('getBool')->with(SetupStagingEvent::CONFIG_FLAG)->willReturn(true);
        $logger = $this->createMock(LoggerInterface::class);
        $mailSender = new MailSender($mailer, $fileSystem, $configService, 0, $logger, 0, $messageBus, true);
        $mail = new Email();

        $logger->expects($this->once())
            ->method('info');

        $fileSystem
            ->expects($this->never())
            ->method('write');

        $messageBus
            ->expects($this->never())
            ->method('dispatch');

        $mailSender->send($mail);
    }

    public function testSendMailWithEnabledDeliveryInStagingMode(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $messageBus = static::createStub(MessageBusInterface::class);
        $fileSystem = static::createStub(FilesystemOperator::class);
        $configService = $this->createMock(SystemConfigService::class);
        $configService->expects($this->once())->method('getBool')->with(SetupStagingEvent::CONFIG_FLAG)->willReturn(false);
        $configService->expects($this->once())->method('get')->with(MailSender::DISABLE_MAIL_DELIVERY)->willReturn(false);
        $mailSender = new MailSender(
            $mailer,
            $fileSystem,
            $configService,
            0,
            static::createStub(LoggerInterface::class),
            0,
            $messageBus,
            false,
        );
        $mail = new Email();

        $mailer
            ->expects($this->once())
            ->method('send')
            ->with($mail);

        $mailSender->send($mail);
    }

    public function testSendMailWithToMuchContent(): void
    {
        $mailer = static::createStub(MailerInterface::class);
        $messageBus = static::createStub(MessageBusInterface::class);
        $fileSystem = static::createStub(FilesystemOperator::class);
        $configService = $this->createMock(SystemConfigService::class);
        $configService->expects($this->once())->method('getBool')->with(SetupStagingEvent::CONFIG_FLAG)->willReturn(false);
        $configService->expects($this->once())->method('get')->with(MailSender::DISABLE_MAIL_DELIVERY)->willReturn(false);
        $mailSender = new MailSender(
            $mailer,
            $fileSystem,
            $configService,
            5,
            static::createStub(LoggerInterface::class),
            0,
            $messageBus,
            false,
        );

        $mail = new Email();
        $mail->text('foobar');

        $this->expectExceptionObject(MailException::mailBodyTooLong(5));

        $mailSender->send($mail);
    }
}
