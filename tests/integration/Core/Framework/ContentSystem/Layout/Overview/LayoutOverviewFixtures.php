<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeLoader;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Creates the layouts, workspaces and users that the integration tests of the Layout overview, of its labels and of
 * their Admin API routes start from. A layout and a workspace get the id of their name in {@see self::$ids}, so a test
 * names them by their name. A test that also needs the ids of other names passes its own {@see IdsCollection}.
 *
 * @internal
 */
#[Package('framework')]
final readonly class LayoutOverviewFixtures
{
    public function __construct(
        private ContainerInterface $container,
        public IdsCollection $ids = new IdsCollection(),
    ) {
    }

    /**
     * A context of an Admin API caller who is no administrator and holds exactly `$privileges`.
     *
     * @param list<string> $privileges
     */
    public static function createRestrictedContext(array $privileges): Context
    {
        $source = new AdminApiSource(null);
        $source->setPermissions($privileges);

        return Context::createDefaultContext($source);
    }

    /**
     * `$value` with the keys of each object sorted, and each list in its order. A JSON column of MySQL stores the keys
     * of an object in an order of its own, which MariaDB does not, so a test compares a stored state by this.
     *
     * @param array<array-key, mixed> $value
     *
     * @return array<array-key, mixed>
     */
    public static function withSortedKeys(array $value): array
    {
        $value = array_map(static fn (mixed $item): mixed => \is_array($item) ? self::withSortedKeys($item) : $item, $value);

        if (!array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    /**
     * Creates a layout of the resolvable elements `first`, `second` and `third`. When `$createdAt` is given, the layout
     * is created then and last edited then: a layout without a revision dates from its row.
     *
     * @return string the id of the layout
     */
    public function createLayout(string $name, string $rootSource, ?string $createdAt = null): string
    {
        $id = $this->ids->get($name);

        $this->container->get('content_layout.repository')->create([[
            'id' => $id,
            'name' => $name,
            'version' => '1.0.0',
            'rootSource' => $rootSource,
            'layout' => array_map(
                static fn (string $elementId): array => ['id' => $elementId, 'component' => TestElementTypeLoader::RESOLVABLE, 'properties' => []],
                ['first', 'second', 'third'],
            ),
        ]], Context::createDefaultContext());

        if ($createdAt !== null) {
            $this->container->get(Connection::class)->executeStatement(
                'UPDATE `content_layout` SET `created_at` = :createdAt, `updated_at` = NULL WHERE `id` = :id',
                ['createdAt' => $createdAt . '.000', 'id' => Uuid::fromHexToBytes($id)],
            );
        }

        return $id;
    }

    /**
     * Creates a workspace whose canvas has one frame for each of `$layoutNames`; a name without a layout stands for a
     * layout that does not exist any more. `$createdById` is the user who created the workspace.
     *
     * @param list<string> $layoutNames
     *
     * @return string the id of the workspace
     */
    public function createWorkspace(string $name, array $layoutNames, ?string $createdById = null): string
    {
        $id = $this->ids->get($name);

        $this->container->get('content_workspace.repository')->create([[
            'id' => $id,
            'name' => $name,
            'configuration' => [
                'frames' => array_map(fn (string $layoutName): array => [
                    'id' => Uuid::randomHex(),
                    'layoutId' => $this->ids->get($layoutName),
                    'x' => 0,
                    'y' => 0,
                    'width' => 1480,
                    'height' => 900,
                    'viewport' => 'desktop',
                    'previewEntityId' => null,
                ], $layoutNames),
                'previewSalesChannelId' => null,
                'canvas' => ['panX' => 0, 'panY' => 0, 'zoom' => 1],
            ],
        ]], Context::createDefaultContext());

        if ($createdById !== null) {
            $this->container->get(Connection::class)->executeStatement(
                'UPDATE `content_workspace` SET `created_by_id` = :userId WHERE `id` = :id',
                ['userId' => Uuid::fromHexToBytes($createdById), 'id' => Uuid::fromHexToBytes($id)],
            );
        }

        return $id;
    }

    /**
     * Creates an active user who is no administrator.
     *
     * @return string the id of the user
     */
    public function createUser(string $username, string $firstName = '', string $lastName = ''): string
    {
        $id = Uuid::randomHex();
        $connection = $this->container->get(Connection::class);

        $connection->insert('user', [
            'id' => Uuid::fromHexToBytes($id),
            'username' => $username,
            'password' => TestDefaults::HASHED_PASSWORD,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $username . '@example.com',
            'locale_id' => $connection->fetchOne('SELECT `locale_id` FROM `language` WHERE `id` = :id', ['id' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM)]),
            'active' => 1,
            'admin' => 0,
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        return $id;
    }
}
