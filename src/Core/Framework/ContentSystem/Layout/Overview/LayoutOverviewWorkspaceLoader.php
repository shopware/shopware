<?php declare(strict_types=1);

namespace Shopware\Core\Framework\ContentSystem\Layout\Overview;

use Doctrine\DBAL\Connection;
use Shopware\Core\Content\Media\Core\Application\AbstractMediaUrlGenerator;
use Shopware\Core\Content\Media\Core\Params\UrlParams;
use Shopware\Core\Content\Media\Core\Params\UrlParamsSource;
use Shopware\Core\Content\Media\MediaDefinition;
use Shopware\Core\Framework\ContentSystem\Workspace\ContentWorkspaceDefinition;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\User\UserDefinition;

/**
 * Reads every workspace of the Experience Studio for the Layout overview in one statement, with the layouts on its
 * canvas: a workspace stores no drafts, only the frames of its canvas, and each frame names a layout. A layout is in
 * a workspace when at least one frame of the workspace names it.
 *
 * The left panel of the Overview lists every workspace, so every workspace is read on each call. Of its
 * `configuration`, the statement answers only the layout ids of its frames: the canvas, the positions, the viewports
 * and the preview settings of the frames are neither transferred nor decoded. The database still reads each
 * configuration to extract the ids, so the cost grows with the number of workspaces and frames.
 *
 * The caller's privileges decide what is read: nothing without the read privilege of the workspace, no creator
 * without the read privilege of the user, and no picture of the creator without the read privilege of the media.
 *
 * @internal
 *
 * @final
 *
 * @codeCoverageIgnore
 *
 * @see \Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewWorkspaceLoaderTest
 *
 * @phpstan-type OverviewWorkspaceSource array{id: string, name: string, createdAt: string, createdBy: array{id: string, name: string, avatarUrl: string|null}|null, layoutIds: list<string>}
 */
#[Package('framework')]
readonly class LayoutOverviewWorkspaceLoader
{
    public const READ_PRIVILEGE = ContentWorkspaceDefinition::ENTITY_NAME . ':read';

    private const USER_READ_PRIVILEGE = UserDefinition::ENTITY_NAME . ':read';

    private const MEDIA_READ_PRIVILEGE = MediaDefinition::ENTITY_NAME . ':read';

    public function __construct(
        private Connection $connection,
        private AbstractMediaUrlGenerator $mediaUrlGenerator,
    ) {
    }

    /**
     * @return list<OverviewWorkspaceSource> every workspace, by name; `layoutIds` are the layouts its frames name,
     *                                       each once, in the order of the frames, whether the layout exists or not
     */
    public function load(Context $context): array
    {
        if (!$context->isAllowed(self::READ_PRIVILEGE)) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT LOWER(HEX(`workspace`.`id`)) AS `id`,
                    `workspace`.`name`,
                    JSON_EXTRACT(`workspace`.`configuration`, '$.frames[*].layoutId') AS `layout_ids`,
                    `workspace`.`created_at`,
                    LOWER(HEX(`user`.`id`)) AS `user_id`,
                    `user`.`first_name`,
                    `user`.`last_name`,
                    `user`.`username`,
                    `avatar`.`path` AS `avatar_path`,
                    COALESCE(`avatar`.`updated_at`, `avatar`.`created_at`) AS `avatar_updated_at`
                FROM `content_workspace` `workspace`
                LEFT JOIN `user` ON `user`.`id` = `workspace`.`created_by_id`
                LEFT JOIN `media` `avatar` ON `avatar`.`id` = `user`.`avatar_id`
                ORDER BY `workspace`.`name`, `workspace`.`id`
                SQL,
        );

        $withCreator = $context->isAllowed(self::USER_READ_PRIVILEGE);
        $avatarUrls = $withCreator && $context->isAllowed(self::MEDIA_READ_PRIVILEGE) ? $this->generateAvatarUrls($rows) : [];

        $workspaces = [];
        foreach ($rows as $row) {
            $workspaces[] = [
                'id' => (string) $row['id'],
                'name' => (string) $row['name'],
                'createdAt' => LayoutOverviewValues::formatDate((string) $row['created_at']),
                'createdBy' => $withCreator && $row['user_id'] !== null ? [
                    'id' => (string) $row['user_id'],
                    'name' => $this->nameUser((string) $row['first_name'], (string) $row['last_name'], (string) $row['username']),
                    'avatarUrl' => $avatarUrls[(string) $row['user_id']] ?? null,
                ] : null,
                'layoutIds' => $this->readLayoutIds($row['layout_ids']),
            ];
        }

        return $workspaces;
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<array-key, string> the URL of each creator's picture, by the id of the user
     */
    private function generateAvatarUrls(array $rows): array
    {
        $params = [];
        foreach ($rows as $row) {
            $path = $row['avatar_path'] ?? null;

            if ($row['user_id'] === null || !\is_string($path) || $path === '') {
                continue;
            }

            $params[(string) $row['user_id']] = new UrlParams(
                id: (string) $row['user_id'],
                source: UrlParamsSource::MEDIA,
                path: $path,
                updatedAt: \is_string($row['avatar_updated_at']) ? new \DateTimeImmutable($row['avatar_updated_at']) : null,
            );
        }

        return $params === [] ? [] : $this->mediaUrlGenerator->generate($params);
    }

    private function nameUser(string $firstName, string $lastName, string $username): string
    {
        $name = trim($firstName . ' ' . $lastName);

        return $name !== '' ? $name : $username;
    }

    /**
     * @param mixed $extracted the JSON array of the `layoutId` of each frame that has one, in the order of the frames,
     *                         or `null` when no frame has one or the configuration has no frames
     *
     * @return list<string> each layout id once, in lower case; a value that is no string names no layout
     */
    private function readLayoutIds(mixed $extracted): array
    {
        $values = \is_string($extracted) ? json_decode($extracted, true, 512, \JSON_THROW_ON_ERROR) : [];

        $layoutIds = [];
        foreach (\is_array($values) ? $values : [] as $layoutId) {
            if (\is_string($layoutId)) {
                $layoutIds[strtolower($layoutId)] = true;
            }
        }

        return array_map('strval', array_keys($layoutIds));
    }
}
