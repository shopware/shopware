<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\DocumentV2\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Checkout\Document\Renderer\InvoiceRenderer;
use Shopware\Core\Checkout\Document\Renderer\ZugferdEmbeddedRenderer;
use Shopware\Core\Checkout\Document\Renderer\ZugferdRenderer;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Deprecation\BCChange\ClassMoved;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * @internal - Fetch the $referenceDocumentId if set, otherwise fetch the latest document
 */
#[Package('after-sales')]
#[ClassMoved(version: 'v6.9.0', previousClassName: 'Shopware\Core\Checkout\Document\Service\ReferenceInvoiceLoader')]
final readonly class ReferenceInvoiceLoader
{
    /**
     * @internal
     */
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return array<string, string>
     */
    public function load(string $orderId, ?string $referenceDocumentId = null, ?string $deepLinkCodeRendererConfig = null): array
    {
        $builder = $this->connection->createQueryBuilder();

        $builder->select(
            'LOWER(HEX(`document`.`id`)) as id',
            'LOWER(HEX(`document`.`order_id`)) as orderId',
            'LOWER(HEX(`document`.`order_version_id`)) as orderVersionId',
            'LOWER(HEX(`order`.`version_id`)) as versionId',
            '`order`.`deep_link_code` as deepLinkCode',
            '`document`.`config` as config',
            '`document`.`document_number` as documentNumber',
        )->from('`document`', '`document`')
            ->innerJoin('`document`', '`document_type`', '`document_type`', '`document`.`document_type_id` = `document_type`.`id`')
            ->leftJoin('`document`', '`order`', '`order`', '`document`.`order_id` = `order`.`id` AND `document`.`order_version_id` = `order`.`version_id`');

        $builder->where('`document_type`.`technical_name` IN (:technicalNames)')
            ->andWhere('`document`.`order_id` = :orderId');

        $builder->setParameter('technicalNames', [InvoiceRenderer::TYPE, ZugferdRenderer::TYPE, ZugferdEmbeddedRenderer::TYPE], ArrayParameterType::STRING);
        $builder->setParameter('orderId', Uuid::fromHexToBytes($orderId));

        $builder->orderBy('`document`.`sent`', 'DESC');
        $builder->addOrderBy('`document`.`created_at`', 'DESC');

        if ($referenceDocumentId && Uuid::isValid($referenceDocumentId)) {
            $builder->andWhere('`document`.`id` = :documentId');
            $builder->setParameter('documentId', Uuid::fromHexToBytes($referenceDocumentId));
        }

        $documents = $builder->executeQuery()->fetchAllAssociative();

        if ($documents === []) {
            return [];
        }

        $results = array_filter($documents, static function (array $document) use ($deepLinkCodeRendererConfig): bool {
            if ($deepLinkCodeRendererConfig !== null && $deepLinkCodeRendererConfig !== '') {
                return $document['orderVersionId'] === $document['versionId']
                    && $deepLinkCodeRendererConfig === $document['deepLinkCode'];
            }

            return $document['orderVersionId'] === $document['versionId'];
        });

        // Set the order version ID to LIVE_VERSION if no matching documents were found
        $documents[0]['orderVersionId'] = Defaults::LIVE_VERSION;

        // Return the first document from the filtered results, or the first document if no filter was applied
        return $results === [] ? $documents[0] : reset($results);
    }
}
