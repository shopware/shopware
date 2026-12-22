<?php declare(strict_types=1);

namespace Shopware\Core\Content\Cms\Migration\Api;

use Shopware\Core\Content\Cms\Migration\CmsPageMigrator;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Serves the migration of an old CMS page to the Administration, which opens the result as a new, unsaved layout.
 *
 * @internal
 */
#[Package('discovery')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
class CmsPageMigrationController
{
    public function __construct(private readonly CmsPageMigrator $migrator)
    {
    }

    #[Route(
        path: '/api/_action/cms/page/{cmsPageId}/content-layout',
        name: 'api.action.cms.page.content_layout',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['cms_page:read', 'cms_section:read', 'cms_block:read', 'cms_slot:read', 'cms_slot_translation:read']],
        methods: [Request::METHOD_GET],
    )]
    public function migrate(string $cmsPageId, Context $context): JsonResponse
    {
        $result = $this->migrator->migrate($cmsPageId, $context);

        return new JsonResponse(['name' => $result->name, 'rootSource' => $result->rootSource, 'layout' => $result->layout]);
    }
}
