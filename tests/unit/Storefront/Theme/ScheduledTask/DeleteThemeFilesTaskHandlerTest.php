<?php

declare(strict_types=1);

namespace Shopware\Tests\Unit\Storefront\Theme\ScheduledTask;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Adapter\Cache\CacheInvalidator;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Storefront\Theme\AbstractThemePathBuilder;
use Shopware\Storefront\Theme\ScheduledTask\DeleteThemeFilesTaskHandler;

/**
 * @internal
 */
#[CoversClass(DeleteThemeFilesTaskHandler::class)]
class DeleteThemeFilesTaskHandlerTest extends TestCase
{
    private Filesystem $filesystem;

    private CacheInvalidator&MockObject $cacheInvalidator;

    private DeleteThemeFilesTaskHandler $handler;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $this->cacheInvalidator = $this->createMock(CacheInvalidator::class);

        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([
            ['salesChannelId' => 'salesChannelId', 'themeId' => 'themeId'],
        ]);

        $themePathBuilder = $this->createMock(AbstractThemePathBuilder::class);
        $themePathBuilder->method('assemblePath')->willReturn('usedPrefix');

        $this->handler = new DeleteThemeFilesTaskHandler(
            $this->createMock(EntityRepository::class),
            $this->createMock(LoggerInterface::class),
            $connection,
            $this->filesystem,
            $this->cacheInvalidator,
            $themePathBuilder
        );
    }

    public function testUsedDirectoriesAreKept(): void
    {
        $this->filesystem->write('theme/usedPrefix/css/all.css', 'css');
        $this->filesystem->write('theme/themeId/assets/logo.png', 'png');

        $this->cacheInvalidator->expects($this->never())->method('invalidate');

        $this->handler->run();

        static::assertTrue($this->filesystem->fileExists('theme/usedPrefix/css/all.css'));
        static::assertTrue($this->filesystem->fileExists('theme/themeId/assets/logo.png'));
        static::assertFalse($this->filesystem->fileExists('theme/usedPrefix/.retired'));
    }

    public function testRetiredMarkerIsRemovedWhenDirectoryIsUsedAgain(): void
    {
        $this->filesystem->write('theme/usedPrefix/css/all.css', 'css');
        $this->filesystem->write('theme/usedPrefix/.retired', (string) $this->timestamp('-48 hours'));

        $this->handler->run();

        static::assertTrue($this->filesystem->fileExists('theme/usedPrefix/css/all.css'));
        static::assertFalse($this->filesystem->fileExists('theme/usedPrefix/.retired'));
    }

    public function testUnusedDirectoryWithOldFilesIsMarkedAsRetiredInsteadOfBeingDeleted(): void
    {
        $this->filesystem->write('theme/oldPrefix/css/all.css', 'css', ['timestamp' => $this->timestamp('-25 hours')]);

        $this->cacheInvalidator->expects($this->never())->method('invalidate');

        $this->handler->run();

        static::assertTrue($this->filesystem->fileExists('theme/oldPrefix/css/all.css'));
        static::assertEqualsWithDelta($this->timestamp(), (int) $this->filesystem->read('theme/oldPrefix/.retired'), 5);
    }

    public function testDirectoryStillBeingWrittenIsNotMarked(): void
    {
        $this->filesystem->write('theme/inProgressPrefix/css/all.css', 'css', ['timestamp' => $this->timestamp('-25 hours')]);
        $this->filesystem->write('theme/inProgressPrefix/js/all.js', 'js', ['timestamp' => $this->timestamp('-1 minute')]);

        $this->handler->run();

        static::assertFalse($this->filesystem->fileExists('theme/inProgressPrefix/.retired'));
    }

    public function testEmptyDirectoryIsMarkedAsRetired(): void
    {
        $this->filesystem->createDirectory('theme/emptyPrefix');

        $this->handler->run();

        static::assertEqualsWithDelta($this->timestamp(), (int) $this->filesystem->read('theme/emptyPrefix/.retired'), 5);
    }

    public function testUnusedDirectoryIsKeptWithinGracePeriod(): void
    {
        $this->filesystem->write('theme/oldPrefix/css/all.css', 'css');
        $retiredAt = (string) $this->timestamp('-23 hours');
        $this->filesystem->write('theme/oldPrefix/.retired', $retiredAt);

        $this->handler->run();

        static::assertTrue($this->filesystem->fileExists('theme/oldPrefix/css/all.css'));
        static::assertSame($retiredAt, $this->filesystem->read('theme/oldPrefix/.retired'));
    }

    public function testUnusedDirectoryIsDeletedAfterGracePeriod(): void
    {
        $this->filesystem->write('theme/oldPrefix/css/all.css', 'css');
        $this->filesystem->write('theme/oldPrefix/.retired', (string) $this->timestamp('-25 hours'));
        $this->filesystem->write('theme/olderPrefix/js/all.js', 'js');
        $this->filesystem->write('theme/olderPrefix/.retired', (string) $this->timestamp('-3 days'));

        $invalidated = [];
        $this->cacheInvalidator->expects($this->exactly(2))->method('invalidate')
            ->willReturnCallback(static function (array $tags) use (&$invalidated): void {
                $invalidated[] = $tags;
            });

        $this->handler->run();

        static::assertFalse($this->filesystem->directoryExists('theme/oldPrefix'));
        static::assertFalse($this->filesystem->directoryExists('theme/olderPrefix'));
        static::assertEqualsCanonicalizing([['theme_scripts_theme/oldPrefix'], ['theme_scripts_theme/olderPrefix']], $invalidated);
    }

    public function testUnreadableMarkerIsRewritten(): void
    {
        $this->filesystem->write('theme/oldPrefix/css/all.css', 'css', ['timestamp' => $this->timestamp('-25 hours')]);
        $this->filesystem->write('theme/oldPrefix/.retired', 'not-a-timestamp', ['timestamp' => $this->timestamp('-25 hours')]);

        $this->handler->run();

        static::assertTrue($this->filesystem->fileExists('theme/oldPrefix/css/all.css'));
        static::assertEqualsWithDelta($this->timestamp(), (int) $this->filesystem->read('theme/oldPrefix/.retired'), 5);
    }

    private function timestamp(string $modifier = 'now'): int
    {
        return (new \DateTimeImmutable())->modify($modifier)->getTimestamp();
    }
}
