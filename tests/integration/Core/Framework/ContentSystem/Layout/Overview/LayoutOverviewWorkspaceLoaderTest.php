<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewWorkspaceLoader;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\Framework\IdsCollection;

/**
 * @internal
 */
#[Package('framework')]
class LayoutOverviewWorkspaceLoaderTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private IdsCollection $ids;

    private LayoutOverviewFixtures $fixtures;

    private LayoutOverviewWorkspaceLoader $loader;

    protected function setUp(): void
    {
        $this->ids = new IdsCollection();
        $this->fixtures = new LayoutOverviewFixtures(static::getContainer(), $this->ids);
        $this->loader = static::getContainer()->get(LayoutOverviewWorkspaceLoader::class);
    }

    #[TestDox('lists every workspace by name with the layouts its frames name, each layout once')]
    public function testListsEveryWorkspaceWithTheLayoutsOfItsFrames(): void
    {
        $this->fixtures->createWorkspace('Spring collection 2027', ['colour-family', 'inspiration', 'colour-family']);
        $this->fixtures->createWorkspace('Autumn 2026', []);
        $this->fixtures->createWorkspace('Hero ideas', ['community']);

        $workspaces = array_column($this->loader->load(Context::createDefaultContext()), null, 'name');

        static::assertSame(['Autumn 2026', 'Hero ideas', 'Spring collection 2027'], array_keys($workspaces));
        static::assertSame($this->ids->get('Spring collection 2027'), $workspaces['Spring collection 2027']['id']);
        static::assertSame([$this->ids->get('colour-family'), $this->ids->get('inspiration')], $workspaces['Spring collection 2027']['layoutIds']);
        static::assertSame([$this->ids->get('community')], $workspaces['Hero ideas']['layoutIds']);
        static::assertSame([], $workspaces['Autumn 2026']['layoutIds']);
        static::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $workspaces['Autumn 2026']['createdAt']);
    }

    #[TestDox('lists a layout that frames name in upper and in lower case once, in lower case')]
    public function testListsALayoutIdInUpperCaseOnceInLowerCase(): void
    {
        $this->fixtures->createWorkspace('Hero ideas', []);
        $this->storeConfiguration('Hero ideas', ['frames' => [
            ['layoutId' => strtoupper($this->ids->get('community'))],
            ['layoutId' => $this->ids->get('inspiration')],
            ['layoutId' => $this->ids->get('community')],
        ]]);

        $workspaces = $this->loader->load(Context::createDefaultContext());

        static::assertSame([$this->ids->get('community'), $this->ids->get('inspiration')], $workspaces[0]['layoutIds']);
    }

    #[TestDox('reads no layout from a frame without a layout id or with one that is no text, and none from a configuration without frames')]
    public function testReadsOnlyTheLayoutIdsThatFramesNameAsText(): void
    {
        $this->fixtures->createWorkspace('Hero ideas', []);
        $this->fixtures->createWorkspace('Autumn 2026', []);
        $this->storeConfiguration('Hero ideas', ['frames' => [
            ['id' => Uuid::randomHex()],
            ['layoutId' => 12],
            ['layoutId' => null],
            'not a frame',
            ['layoutId' => $this->ids->get('community')],
        ]]);
        $this->storeConfiguration('Autumn 2026', ['canvas' => ['panX' => 0, 'panY' => 0, 'zoom' => 1]]);

        $workspaces = array_column($this->loader->load(Context::createDefaultContext()), null, 'name');

        static::assertSame([$this->ids->get('community')], $workspaces['Hero ideas']['layoutIds']);
        static::assertSame([], $workspaces['Autumn 2026']['layoutIds']);
    }

    #[TestDox('names the user who created a workspace, by the username when the user has no name')]
    public function testNamesTheCreatorOfAWorkspace(): void
    {
        $annaId = $this->fixtures->createUser('anna', 'Anna', 'Berger');
        $botId = $this->fixtures->createUser('import-bot');
        $this->fixtures->createWorkspace('Wallpaper collab launch', [], createdById: $annaId);
        $this->fixtures->createWorkspace('Imported', [], createdById: $botId);
        $this->fixtures->createWorkspace('Hero ideas', []);

        $workspaces = array_column($this->loader->load(Context::createDefaultContext()), null, 'name');

        static::assertSame(['id' => $annaId, 'name' => 'Anna Berger', 'avatarUrl' => null], $workspaces['Wallpaper collab launch']['createdBy']);
        static::assertSame(['id' => $botId, 'name' => 'import-bot', 'avatarUrl' => null], $workspaces['Imported']['createdBy']);
        static::assertNull($workspaces['Hero ideas']['createdBy']);
    }

    #[TestDox('reads no workspace for a caller without the read privilege of the workspace')]
    public function testReadsNothingWithoutTheReadPrivilege(): void
    {
        $this->fixtures->createWorkspace('Hero ideas', ['community']);

        static::assertSame([], $this->loader->load(LayoutOverviewFixtures::createRestrictedContext(['content_layout:read'])));
    }

    #[TestDox('keeps the creator back from a caller who may read workspaces but not users')]
    public function testKeepsTheCreatorBackWithoutTheReadPrivilegeOfTheUser(): void
    {
        $annaId = $this->fixtures->createUser('anna', 'Anna', 'Berger');
        $this->fixtures->createWorkspace('Hero ideas', ['community'], createdById: $annaId);

        $viewer = $this->loader->load(LayoutOverviewFixtures::createRestrictedContext(['content_workspace:read']));
        $userReader = $this->loader->load(LayoutOverviewFixtures::createRestrictedContext(['content_workspace:read', 'user:read']));

        static::assertSame(['Hero ideas'], array_column($viewer, 'name'));
        static::assertSame([$this->ids->get('community')], $viewer[0]['layoutIds']);
        static::assertNull($viewer[0]['createdBy']);
        static::assertSame(['id' => $annaId, 'name' => 'Anna Berger', 'avatarUrl' => null], $userReader[0]['createdBy']);
    }

    #[TestDox('links the profile picture of the creator for a caller who may read media')]
    public function testLinksTheProfilePictureOfTheCreator(): void
    {
        $annaId = $this->fixtures->createUser('anna', 'Anna', 'Berger');
        $this->setAvatar($annaId, 'media/4f/0a/anna.jpg');
        $this->fixtures->createWorkspace('Hero ideas', [], createdById: $annaId);

        $withMedia = $this->loader->load(LayoutOverviewFixtures::createRestrictedContext(['content_workspace:read', 'user:read', 'media:read']));
        $withoutMedia = $this->loader->load(LayoutOverviewFixtures::createRestrictedContext(['content_workspace:read', 'user:read']));

        static::assertIsArray($withMedia[0]['createdBy']);
        static::assertIsString($withMedia[0]['createdBy']['avatarUrl']);
        static::assertMatchesRegularExpression('#^https?://.+/media/4f/0a/anna\.jpg\?ts=\d+$#', $withMedia[0]['createdBy']['avatarUrl']);
        static::assertSame(['id' => $annaId, 'name' => 'Anna Berger', 'avatarUrl' => null], $withoutMedia[0]['createdBy']);
    }

    /**
     * Stores the configuration as it is, past the write validator of the workspace, as a migration or a direct write
     * could.
     *
     * @param array<string, mixed> $configuration
     */
    private function storeConfiguration(string $workspaceName, array $configuration): void
    {
        static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE `content_workspace` SET `configuration` = :configuration WHERE `id` = :id',
            ['configuration' => json_encode($configuration, \JSON_THROW_ON_ERROR), 'id' => Uuid::fromHexToBytes($this->ids->get($workspaceName))],
        );
    }

    private function setAvatar(string $userId, string $path): void
    {
        $mediaId = Uuid::randomHex();
        $connection = static::getContainer()->get(Connection::class);

        $connection->insert('media', [
            'id' => Uuid::fromHexToBytes($mediaId),
            'path' => $path,
            'file_name' => 'anna',
            'file_extension' => 'jpg',
            'mime_type' => 'image/jpeg',
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
        $connection->update('user', ['avatar_id' => Uuid::fromHexToBytes($mediaId)], ['id' => Uuid::fromHexToBytes($userId)]);
    }
}
