<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Content\Cookie\ConsentLog\Command;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Cookie\ConsentLog\Command\ExportCookieConsentLogCommand;
use Shopware\Core\Content\Cookie\ConsentLog\CookieConsentAction;
use Shopware\Core\Content\Cookie\ConsentLog\CookieConsentDecision;
use Shopware\Core\Content\Cookie\ConsentLog\CookieConsentLogStorageInterface;
use Shopware\Core\Content\Cookie\ConsentLog\CookieConsentRecord;
use Shopware\Core\Content\Cookie\CookieException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\JsonStreamer\JsonStreamWriter;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(ExportCookieConsentLogCommand::class)]
class ExportCookieConsentLogCommandTest extends TestCase
{
    public function testItExportsTheRequestedRangeAsOneJsonArray(): void
    {
        $storage = $this->createMock(CookieConsentLogStorageInterface::class);
        $storage->expects($this->never())->method('getSnapshotJson');
        $storage->expects($this->once())
            ->method('iterate')
            ->with(
                static::callback(static fn (\DateTimeInterface $from) => $from->format('Y-m-d H:i:s') === '2026-01-01 00:00:00'),
                static::callback(static fn (\DateTimeInterface $to) => $to->format('Y-m-d H:i:s') === '2026-07-01 00:00:00'),
                TestDefaults::SALES_CHANNEL,
            )
            ->willReturn($this->records());

        $tester = new CommandTester($this->command($storage));
        $exitCode = $tester->execute([
            '--from' => '2026-01-01',
            '--to' => '2026-07-01',
            '--sales-channel-id' => TestDefaults::SALES_CHANNEL,
        ]);

        static::assertSame(Command::SUCCESS, $exitCode);

        $output = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($output);
        static::assertCount(2, $output);
        static::assertSame('visitor-a', $output[0]['consentId']);
        static::assertSame(['cookie.groupStatistical' => 'accepted'], $output[0]['groupDecisions']);
        static::assertSame(['lorem', 'ipsum'], $output[0]['acceptedCookies']);
        static::assertSame('accept_all', $output[0]['consentAction']);
        static::assertSame('2026-07-13T12:00:00.000+00:00', $output[0]['createdAt']);
        static::assertSame('visitor-b', $output[1]['consentId']);
    }

    public function testSnapshotsAsJsonHoldTheSnapshotOfEveryConfigHashOnce(): void
    {
        $storage = $this->createMock(CookieConsentLogStorageInterface::class);
        $storage->method('iterate')->willReturn([
            $this->record('visitor-a', [], configHash: 'hash-a'),
            $this->record('visitor-b', [], configHash: 'hash-b'),
            $this->record('visitor-c', [], configHash: 'hash-a'),
        ]);
        $storage->expects($this->exactly(2))
            ->method('getSnapshotJson')
            ->willReturnCallback(static fn (string $configHash): string => json_encode(
                [
                    'configHash' => $configHash,
                    'cookieGroups' => [['technicalName' => 'cookie.groupStatistical', 'name' => 'Statistics']],
                    'createdAt' => '2026-07-13T12:00:00.000+00:00',
                ],
                \JSON_THROW_ON_ERROR,
            ));

        $tester = new CommandTester($this->command($storage));
        $exitCode = $tester->execute(['--snapshots' => true]);

        static::assertSame(Command::SUCCESS, $exitCode);

        $output = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($output);
        static::assertSame(['hash-a', 'hash-b'], array_keys($output));
        static::assertSame(
            [
                'configHash' => 'hash-b',
                'cookieGroups' => [['technicalName' => 'cookie.groupStatistical', 'name' => 'Statistics']],
                'createdAt' => '2026-07-13T12:00:00.000+00:00',
            ],
            $output['hash-b'],
        );
    }

    public function testASnapshotThatIsNotStoredIsNullInJson(): void
    {
        $storage = static::createStub(CookieConsentLogStorageInterface::class);
        $storage->method('iterate')->willReturn([$this->record('visitor-a', [])]);
        $storage->method('getSnapshotJson')->willReturn(null);

        $tester = new CommandTester($this->command($storage));
        $tester->execute(['--snapshots' => true]);

        static::assertSame('{"hash":null}' . "\n", $tester->getDisplay());
    }

    public function testJsonLargerThanOneBlockStaysOneValidArray(): void
    {
        // About 300 bytes per record, so this spans several blocks
        $records = (function () {
            for ($i = 0; $i < 1000; ++$i) {
                yield $this->record('visitor-' . $i, ['lorem']);
            }
        })();

        $storage = static::createStub(CookieConsentLogStorageInterface::class);
        $storage->method('iterate')->willReturn($records);

        $tester = new CommandTester($this->command($storage));
        $tester->execute([]);

        $output = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($output);
        static::assertCount(1000, $output);
        static::assertSame('visitor-999', $output[999]['consentId']);
    }

    public function testJsonValuesAreNotChangedByTheConsoleFormatter(): void
    {
        $storage = static::createStub(CookieConsentLogStorageInterface::class);
        $storage->method('iterate')->willReturn([$this->record('visitor-a', ['<info>lorem</info>'])]);

        $tester = new CommandTester($this->command($storage));
        $tester->execute([]);

        $output = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($output);
        static::assertSame(['<info>lorem</info>'], $output[0]['acceptedCookies']);
    }

    public function testStoredSnapshotJsonIsExportedUnchanged(): void
    {
        $snapshotJson = '{"configHash":"hash","cookieGroups":[{"technicalName":"statistics","name":"<info>Statistics</info>","extensions":{"settings":{}}}],"createdAt":"2026-07-13T12:00:00.000+00:00"}';
        $storage = static::createStub(CookieConsentLogStorageInterface::class);
        $storage->method('iterate')->willReturn([$this->record('visitor-a', [])]);
        $storage->method('getSnapshotJson')->willReturn($snapshotJson);

        $tester = new CommandTester($this->command($storage));
        $tester->execute(['--snapshots' => true]);

        static::assertSame('{"hash":' . $snapshotJson . "}\n", $tester->getDisplay());
    }

    public function testInvalidSnapshotJsonFailsTheExport(): void
    {
        $storage = static::createStub(CookieConsentLogStorageInterface::class);
        $storage->method('iterate')->willReturn([$this->record('visitor-a', [])]);
        $storage->method('getSnapshotJson')->willReturn('{');

        $this->expectExceptionObject(CookieException::invalidConsentSnapshotJson('hash'));

        $tester = new CommandTester($this->command($storage));
        $tester->execute(['--snapshots' => true]);
    }

    /**
     * @param array<string, string|bool> $options
     */
    #[DataProvider('emptyExports')]
    public function testAnEmptyRangeIsAnEmptyExport(array $options, string $expectedOutput): void
    {
        $storage = $this->createMock(CookieConsentLogStorageInterface::class);
        $storage->method('iterate')->willReturn([]);
        $storage->expects($this->never())->method('getSnapshotJson');

        $tester = new CommandTester($this->command($storage));
        $tester->execute($options);

        static::assertSame($expectedOutput, $tester->getDisplay());
    }

    public static function emptyExports(): \Generator
    {
        yield 'decisions as JSON are an empty array' => [[], "[]\n"];
        yield 'decisions as CSV are only the header row' => [['--format' => 'csv'], "consentId,createdAt,consentAction,salesChannelId,languageId,configHash,groupDecisions,acceptedCookies\n"];
        yield 'snapshots as JSON are an empty object' => [['--snapshots' => true], "{}\n"];
        yield 'snapshots as CSV are only the header row' => [['--snapshots' => true, '--format' => 'csv'], "configHash,createdAt,groupTechnicalName,groupName,groupDescription,groupIsRequired,cookie,cookieName,cookieDescription,cookieExpiration,cookieHidden\n"];
    }

    public function testItExportsCsvWithAHeaderRow(): void
    {
        $storage = $this->createMock(CookieConsentLogStorageInterface::class);
        $storage->method('iterate')->willReturn($this->records());
        $storage->expects($this->never())->method('getSnapshotJson');

        $tester = new CommandTester($this->command($storage));
        $exitCode = $tester->execute(['--format' => 'csv']);

        static::assertSame(Command::SUCCESS, $exitCode);

        $lines = explode("\n", trim($tester->getDisplay()));
        static::assertCount(3, $lines);
        static::assertSame(
            'consentId,createdAt,consentAction,salesChannelId,languageId,configHash,groupDecisions,acceptedCookies',
            $lines[0],
        );
        static::assertSame(
            'visitor-a,2026-07-13T12:00:00.000+00:00,accept_all,sales-channel-id,language-id,hash,"{""cookie.groupStatistical"":""accepted""}","[""lorem"",""ipsum""]"',
            $lines[1],
        );
        static::assertStringStartsWith('visitor-b,', $lines[2]);
    }

    public function testSnapshotsAsCsvHaveOneRowPerCookie(): void
    {
        $storage = static::createStub(CookieConsentLogStorageInterface::class);
        $storage->method('iterate')->willReturn([$this->record('visitor-a', [])]);
        $storage->method('getSnapshotJson')->willReturn(json_encode([
            'configHash' => 'hash',
            'cookieGroups' => [
                [
                    'technicalName' => 'cookie.groupRequired',
                    'name' => 'Technically required',
                    'description' => 'Needed by the shop',
                    'isRequired' => true,
                    'entries' => [
                        ['cookie' => 'session-', 'name' => 'Session', 'hidden' => false],
                        ['cookie' => 'cookie-preference', 'name' => 'Cookie preferences', 'expiration' => 30, 'hidden' => true],
                    ],
                ],
                // A group without entries is a cookie itself
                ['technicalName' => 'cookie.groupMarketing', 'name' => 'Marketing', 'isRequired' => false, 'cookie' => 'marketing', 'expiration' => 30],
            ],
            'createdAt' => '2026-07-01T08:30:00.000+00:00',
        ], \JSON_THROW_ON_ERROR));

        $tester = new CommandTester($this->command($storage));
        $exitCode = $tester->execute(['--snapshots' => true, '--format' => 'csv']);

        static::assertSame(Command::SUCCESS, $exitCode);
        static::assertSame(
            [
                'configHash,createdAt,groupTechnicalName,groupName,groupDescription,groupIsRequired,cookie,cookieName,cookieDescription,cookieExpiration,cookieHidden',
                'hash,2026-07-01T08:30:00.000+00:00,cookie.groupRequired,"Technically required","Needed by the shop",1,session-,Session,,,0',
                'hash,2026-07-01T08:30:00.000+00:00,cookie.groupRequired,"Technically required","Needed by the shop",1,cookie-preference,"Cookie preferences",,30,1',
                'hash,2026-07-01T08:30:00.000+00:00,cookie.groupMarketing,Marketing,,0,marketing,,,30,0',
            ],
            explode("\n", trim($tester->getDisplay())),
        );
    }

    public function testASnapshotThatIsNotStoredIsARowWithOnlyTheHashInCsv(): void
    {
        $storage = static::createStub(CookieConsentLogStorageInterface::class);
        $storage->method('iterate')->willReturn([$this->record('visitor-a', [])]);
        $storage->method('getSnapshotJson')->willReturn(null);

        $tester = new CommandTester($this->command($storage));
        $tester->execute(['--snapshots' => true, '--format' => 'csv']);

        static::assertSame('hash,,,,,,,,,,', explode("\n", trim($tester->getDisplay()))[1]);
    }

    public function testCsvValuesAreNotChangedByTheConsoleFormatter(): void
    {
        $storage = static::createStub(CookieConsentLogStorageInterface::class);
        $storage->method('iterate')->willReturn([$this->record('visitor-a', ['<info>lorem</info>'])]);

        $tester = new CommandTester($this->command($storage));
        $tester->execute(['--format' => 'csv']);

        // The console formatter would strip the <info> style tag. The closing tag is JSON-escaped in the cell.
        static::assertStringContainsString('<info>lorem', $tester->getDisplay());
    }

    public function testCsvWithMoreRowsThanOneChunkKeepsEveryRowInOrder(): void
    {
        $records = (function () {
            for ($i = 0; $i < 2500; ++$i) {
                yield $this->record('visitor-' . $i, ['lorem']);
            }
        })();

        $storage = static::createStub(CookieConsentLogStorageInterface::class);
        $storage->method('iterate')->willReturn($records);

        $tester = new CommandTester($this->command($storage));
        $tester->execute(['--format' => 'csv']);

        $lines = explode("\n", trim($tester->getDisplay()));
        static::assertCount(2501, $lines);
        static::assertStringStartsWith('visitor-999,', $lines[1000]);
        static::assertStringStartsWith('visitor-1000,', $lines[1001]);
        static::assertStringStartsWith('visitor-2499,', $lines[2500]);
    }

    public function testCsvIsWrittenToAnOutputWithoutAStream(): void
    {
        $storage = static::createStub(CookieConsentLogStorageInterface::class);
        $storage->method('iterate')->willReturn([$this->record('visitor-a', ['<info>lorem</info>'])]);

        $output = new BufferedOutput();
        $exitCode = $this->command($storage)->run(new ArrayInput(['--format' => 'csv']), $output);

        static::assertSame(Command::SUCCESS, $exitCode);

        $lines = explode("\n", trim($output->fetch()));
        static::assertCount(2, $lines);
        static::assertStringStartsWith('consentId,createdAt,', $lines[0]);
        static::assertStringStartsWith('visitor-a,', $lines[1]);
        static::assertStringContainsString('<info>lorem', $lines[1]);
    }

    public function testItRejectsAnUnknownFormat(): void
    {
        $storage = $this->createMock(CookieConsentLogStorageInterface::class);
        $storage->expects($this->never())->method('iterate');

        $tester = new CommandTester($this->command($storage));
        $exitCode = $tester->execute(['--format' => 'xml']);

        static::assertSame(Command::INVALID, $exitCode);
        static::assertStringContainsString('Unknown format "xml"', $tester->getDisplay());
    }

    public function testItRejectsAnInvalidSalesChannelId(): void
    {
        $storage = $this->createMock(CookieConsentLogStorageInterface::class);
        $storage->expects($this->never())->method('iterate');

        $tester = new CommandTester($this->command($storage));
        $exitCode = $tester->execute(['--sales-channel-id' => 'not-a-uuid']);

        static::assertSame(Command::INVALID, $exitCode);
        static::assertStringContainsString('"not-a-uuid" is not a valid sales channel id', $tester->getDisplay());
    }

    public function testItRejectsAnUnparsableDate(): void
    {
        $storage = $this->createMock(CookieConsentLogStorageInterface::class);
        $storage->expects($this->never())->method('iterate');

        $tester = new CommandTester($this->command($storage));
        $exitCode = $tester->execute(['--from' => 'yesterday-ish']);

        static::assertSame(Command::INVALID, $exitCode);
        static::assertStringContainsString('Invalid --from or --to date', $tester->getDisplay());
        static::assertStringContainsString('(yesterday-ish)', $tester->getDisplay());
    }

    public function testErrorsAreWrittenToStderr(): void
    {
        $tester = new CommandTester($this->command(static::createStub(CookieConsentLogStorageInterface::class)));
        $tester->execute(['--format' => 'xml'], ['capture_stderr_separately' => true]);

        static::assertSame('', $tester->getDisplay());
        static::assertStringContainsString('Unknown format "xml"', $tester->getErrorOutput());
    }

    private function command(CookieConsentLogStorageInterface $storage): ExportCookieConsentLogCommand
    {
        return new ExportCookieConsentLogCommand($storage, JsonStreamWriter::create());
    }

    /**
     * @return list<CookieConsentRecord>
     */
    private function records(): array
    {
        $createdAt = new \DateTimeImmutable('2026-07-13 12:00:00', new \DateTimeZone('UTC'));

        return [
            new CookieConsentRecord(
                consentId: 'visitor-a',
                consentAction: CookieConsentAction::ACCEPT_ALL,
                groupDecisions: ['cookie.groupStatistical' => CookieConsentDecision::ACCEPTED],
                acceptedCookies: ['lorem', 'ipsum'],
                configHash: 'hash',
                salesChannelId: 'sales-channel-id',
                languageId: 'language-id',
                createdAt: $createdAt,
            ),
            new CookieConsentRecord(
                consentId: 'visitor-b',
                consentAction: CookieConsentAction::ACCEPT_REQUIRED,
                groupDecisions: ['cookie.groupStatistical' => CookieConsentDecision::REJECTED],
                acceptedCookies: [],
                configHash: 'hash',
                salesChannelId: 'sales-channel-id',
                languageId: 'language-id',
                createdAt: $createdAt->modify('+1 hour'),
            ),
        ];
    }

    /**
     * @param list<string> $acceptedCookies
     */
    private function record(string $consentId, array $acceptedCookies, string $configHash = 'hash'): CookieConsentRecord
    {
        return new CookieConsentRecord(
            consentId: $consentId,
            consentAction: CookieConsentAction::ACCEPT_SELECTED,
            groupDecisions: ['cookie.groupStatistical' => CookieConsentDecision::PARTIAL],
            acceptedCookies: $acceptedCookies,
            configHash: $configHash,
            salesChannelId: 'sales-channel-id',
            languageId: 'language-id',
            createdAt: new \DateTimeImmutable('2026-07-13 12:00:00', new \DateTimeZone('UTC')),
        );
    }
}
