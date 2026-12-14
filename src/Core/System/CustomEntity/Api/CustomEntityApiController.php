<?php declare(strict_types=1);

namespace Shopware\Core\System\CustomEntity\Api;

use Shopware\Core\Framework\Api\Controller\ApiController;
use Shopware\Core\Framework\Api\Response\ResponseFactoryInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Exception\DefinitionNotFoundException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\CustomEntity\CustomEntityException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * @internal
 */
#[Package('framework')]
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
class CustomEntityApiController extends ApiController
{
    #[Route(path: '/api/custom-entity-{entityName}/{path}', name: 'api.custom_entity_entity.detail', requirements: ['path' => '[0-9a-f]{32}(\/(extensions\/)?[a-zA-Z-]+\/[0-9a-f]{32})*\/?$'], methods: ['GET', 'QUERY'])]
    public function detail(Request $request, Context $context, ResponseFactoryInterface $responseFactory, string $entityName, string $path): Response
    {
        $entity = 'custom-entity-' . $entityName;

        try {
            return parent::detail($request, $context, $responseFactory, $entity, $path);
        } catch (DefinitionNotFoundException) {
            throw CustomEntityException::notFound($entityName);
        }
    }

    #[Route(path: '/api/ce-{entityName}/{path}', name: 'api.ce_entity.detail', requirements: ['path' => '[0-9a-f]{32}(\/(extensions\/)?[a-zA-Z-]+\/[0-9a-f]{32})*\/?$'], methods: ['GET', 'QUERY'])]
    public function detailShorthand(Request $request, Context $context, ResponseFactoryInterface $responseFactory, string $entityName, string $path): Response
    {
        $entity = 'ce-' . $entityName;

        try {
            return parent::detail($request, $context, $responseFactory, $entity, $path);
        } catch (DefinitionNotFoundException) {
            throw CustomEntityException::notFound($entityName);
        }
    }

    #[Route(path: '/api/search-ids/custom-entity-{entityName}{path}', name: 'api.custom_entity_entity.search-ids', requirements: ['path' => '(\/[0-9a-f]{32}\/(extensions\/)?[a-zA-Z-]+)*\/?$'], methods: ['POST', 'QUERY'])]
    public function searchIds(Request $request, Context $context, ResponseFactoryInterface $responseFactory, string $entityName, string $path): Response
    {
        $entity = 'custom-entity-' . $entityName;

        try {
            return parent::searchIds($request, $context, $responseFactory, $entity, $path);
        } catch (DefinitionNotFoundException) {
            throw CustomEntityException::notFound($entityName);
        }
    }

    #[Route(path: '/api/search-ids/ce-{entityName}{path}', name: 'api.ce_entity.search-ids', requirements: ['path' => '(\/[0-9a-f]{32}\/(extensions\/)?[a-zA-Z-]+)*\/?$'], methods: ['POST', 'QUERY'])]
    public function searchIdsShorthand(Request $request, Context $context, ResponseFactoryInterface $responseFactory, string $entityName, string $path): Response
    {
        $entity = 'ce-' . $entityName;

        try {
            return parent::searchIds($request, $context, $responseFactory, $entity, $path);
        } catch (DefinitionNotFoundException) {
            throw CustomEntityException::notFound($entityName);
        }
    }

    #[Route(path: '/api/search/custom-entity-{entityName}{path}', name: 'api.custom_entity_entity.search', requirements: ['path' => '(\/[0-9a-f]{32}\/(extensions\/)?[a-zA-Z-]+)*\/?$'], methods: ['POST', 'QUERY'])]
    public function search(Request $request, Context $context, ResponseFactoryInterface $responseFactory, string $entityName, string $path): Response
    {
        $entity = 'custom-entity-' . $entityName;

        try {
            return parent::search($request, $context, $responseFactory, $entity, $path);
        } catch (DefinitionNotFoundException) {
            throw CustomEntityException::notFound($entityName);
        }
    }

    #[Route(path: '/api/aggregate/custom-entity-{entityName}{path}', name: 'api.custom_entity_entity.aggregate', requirements: ['path' => '(\/[0-9a-f]{32}\/(extensions\/)?[a-zA-Z-]+)*\/?$'], methods: ['POST', 'QUERY'])]
    public function aggregate(Request $request, Context $context, ResponseFactoryInterface $responseFactory, string $entityName, string $path): Response
    {
        $entity = 'custom-entity-' . $entityName;

        try {
            return parent::aggregate($request, $context, $responseFactory, $entity, $path);
        } catch (DefinitionNotFoundException) {
            throw CustomEntityException::notFound($entityName);
        }
    }

    #[Route(path: '/api/search/ce-{entityName}{path}', name: 'api.ce_entity.search', requirements: ['path' => '(\/[0-9a-f]{32}\/(extensions\/)?[a-zA-Z-]+)*\/?$'], methods: ['POST', 'QUERY'])]
    public function searchShorthand(Request $request, Context $context, ResponseFactoryInterface $responseFactory, string $entityName, string $path): Response
    {
        $entity = 'ce-' . $entityName;

        try {
            return parent::search($request, $context, $responseFactory, $entity, $path);
        } catch (DefinitionNotFoundException) {
            throw CustomEntityException::notFound($entityName);
        }
    }

    #[Route(path: '/api/aggregate/ce-{entityName}{path}', name: 'api.ce_entity.aggregate', requirements: ['path' => '(\/[0-9a-f]{32}\/(extensions\/)?[a-zA-Z-]+)*\/?$'], methods: ['POST', 'QUERY'])]
    public function aggregateShorthand(Request $request, Context $context, ResponseFactoryInterface $responseFactory, string $entityName, string $path): Response
    {
        $entity = 'ce-' . $entityName;

        try {
            return parent::aggregate($request, $context, $responseFactory, $entity, $path);
        } catch (DefinitionNotFoundException) {
            throw CustomEntityException::notFound($entityName);
        }
    }

    #[Route(path: '/api/custom-entity-{entityName}{path}', name: 'api.custom_entity_entity.list', requirements: ['path' => '(\/[0-9a-f]{32}\/(extensions\/)?[a-zA-Z-]+)*\/?$'], methods: ['GET', 'QUERY'])]
    public function list(Request $request, Context $context, ResponseFactoryInterface $responseFactory, string $entityName, string $path): Response
    {
        $entity = 'custom-entity-' . $entityName;

        try {
            return parent::list($request, $context, $responseFactory, $entity, $path);
        } catch (DefinitionNotFoundException) {
            throw CustomEntityException::notFound($entityName);
        }
    }

    #[Route(path: '/api/ce-{entityName}{path}', name: 'api.ce_entity.list', requirements: ['path' => '(\/[0-9a-f]{32}\/(extensions\/)?[a-zA-Z-]+)*\/?$'], methods: ['GET', 'QUERY'])]
    public function listShorthand(Request $request, Context $context, ResponseFactoryInterface $responseFactory, string $entityName, string $path): Response
    {
        $entity = 'ce-' . $entityName;

        try {
            return parent::list($request, $context, $responseFactory, $entity, $path);
        } catch (DefinitionNotFoundException) {
            throw CustomEntityException::notFound($entityName);
        }
    }

    #[Route(path: '/api/custom-entity-{entityName}{path}', name: 'api.custom_entity_entity.create', requirements: ['path' => '(\/[0-9a-f]{32}\/(extensions\/)?[a-zA-Z-]+)*\/?$'], methods: ['POST'])]
    public function create(Request $request, Context $context, ResponseFactoryInterface $responseFactory, string $entityName, string $path): Response
    {
        $entity = 'custom-entity-' . $entityName;

        try {
            return parent::create($request, $context, $responseFactory, $entity, $path);
        } catch (DefinitionNotFoundException) {
            throw CustomEntityException::notFound($entityName);
        }
    }

    #[Route(path: '/api/ce-{entityName}{path}', name: 'api.ce_entity.create', requirements: ['path' => '(\/[0-9a-f]{32}\/(extensions\/)?[a-zA-Z-]+)*\/?$'], methods: ['POST'])]
    public function createShorthand(Request $request, Context $context, ResponseFactoryInterface $responseFactory, string $entityName, string $path): Response
    {
        $entity = 'ce-' . $entityName;

        try {
            return parent::create($request, $context, $responseFactory, $entity, $path);
        } catch (DefinitionNotFoundException) {
            throw CustomEntityException::notFound($entityName);
        }
    }

    #[Route(path: '/api/custom-entity-{entityName}/{path}', name: 'api.custom_entity_entity.update', requirements: ['path' => '[0-9a-f]{32}(\/(extensions\/)?[a-zA-Z-]+\/[0-9a-f]{32})*\/?$'], methods: ['PATCH'])]
    public function update(Request $request, Context $context, ResponseFactoryInterface $responseFactory, string $entityName, string $path): Response
    {
        $entity = 'custom-entity-' . $entityName;

        try {
            return parent::update($request, $context, $responseFactory, $entity, $path);
        } catch (DefinitionNotFoundException) {
            throw CustomEntityException::notFound($entityName);
        }
    }

    #[Route(path: '/api/ce-{entityName}/{path}', name: 'api.ce_entity.update', requirements: ['path' => '[0-9a-f]{32}(\/(extensions\/)?[a-zA-Z-]+\/[0-9a-f]{32})*\/?$'], methods: ['PATCH'])]
    public function updateShorthand(Request $request, Context $context, ResponseFactoryInterface $responseFactory, string $entityName, string $path): Response
    {
        $entity = 'ce-' . $entityName;

        try {
            return parent::update($request, $context, $responseFactory, $entity, $path);
        } catch (DefinitionNotFoundException) {
            throw CustomEntityException::notFound($entityName);
        }
    }

    #[Route(path: '/api/custom-entity-{entityName}/{path}', name: 'api.custom_entity_entity.delete', requirements: ['path' => '[0-9a-f]{32}(\/(extensions\/)?[a-zA-Z-]+\/[0-9a-f]{32})*\/?$'], methods: ['DELETE'])]
    public function delete(Request $request, Context $context, ResponseFactoryInterface $responseFactory, string $entityName, string $path): Response
    {
        $entity = 'custom-entity-' . $entityName;

        try {
            return parent::delete($request, $context, $responseFactory, $entity, $path);
        } catch (DefinitionNotFoundException) {
            throw CustomEntityException::notFound($entityName);
        }
    }

    #[Route(path: '/api/ce-{entityName}/{path}', name: 'api.ce_entity.delete', requirements: ['path' => '[0-9a-f]{32}(\/(extensions\/)?[a-zA-Z-]+\/[0-9a-f]{32})*\/?$'], methods: ['DELETE'])]
    public function deleteShorthand(Request $request, Context $context, ResponseFactoryInterface $responseFactory, string $entityName, string $path): Response
    {
        $entity = 'ce-' . $entityName;

        try {
            return parent::delete($request, $context, $responseFactory, $entity, $path);
        } catch (DefinitionNotFoundException) {
            throw CustomEntityException::notFound($entityName);
        }
    }
}
