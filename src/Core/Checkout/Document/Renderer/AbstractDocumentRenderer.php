<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Document\Renderer;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Shopware\Core\Checkout\Customer\CustomerEntity;
use Shopware\Core\Checkout\Customer\Validation\Constraint\CustomerVatIdentification;
use Shopware\Core\Checkout\Document\Struct\DocumentGenerateOperation;
use Shopware\Core\Checkout\DocumentV2\Renderer\AbstractDocumentRenderer as DocumentV2Renderer;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Deprecation\BCChange\ExperimentalReplacement;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[Package('after-sales')]
#[ExperimentalReplacement(
    version: 'v6.9.0',
    feature: 'DOCUMENT_GENERATION_REWORK',
    replacement: DocumentV2Renderer::class,
    description: 'Document types are registered as type classes with data providers in DocumentV2, renderers only produce output formats.',
)]
abstract class AbstractDocumentRenderer
{
    abstract public function supports(): string;

    /**
     * @param array<string, DocumentGenerateOperation> $operations
     */
    abstract public function render(array $operations, Context $context, DocumentRendererConfig $rendererConfig): RendererResult;

    abstract public function getDecorated(): AbstractDocumentRenderer;

    /**
     * @param array<int, string> $ids
     *
     * @return list<array<string, mixed>>
     */
    protected function getOrdersLanguageId(array $ids, string $versionId, Connection $connection): array
    {
        return $connection->fetchAllAssociative(
            '
            SELECT LOWER(HEX(`order`.language_id)) as language_id, LOWER(HEX(`language`.parent_id)) as parent_id, GROUP_CONCAT(DISTINCT LOWER(HEX(`order`.id))) as ids
            FROM `order`
            LEFT JOIN `language` ON `language`.id = `order`.language_id
            WHERE `order`.`id` IN (:ids)
            AND `order`.`version_id` = :versionId
            AND `order`.`language_id` IS NOT NULL
            GROUP BY `order`.`language_id`, `language`.`parent_id`',
            ['ids' => Uuid::fromHexToBytesList($ids), 'versionId' => Uuid::fromHexToBytes($versionId)],
            ['ids' => ArrayParameterType::BINARY]
        );
    }

    /**
     * @param array<string, mixed> $orderLanguage a row of getOrdersLanguageId()
     *
     * @return list<string>
     */
    protected function getOrderLanguageIdChain(array $orderLanguage): array
    {
        return \array_values(\array_unique(\array_filter([
            $orderLanguage['language_id'] ?? null,
            $orderLanguage['parent_id'] ?? null,
            Defaults::LANGUAGE_SYSTEM,
        ], \is_string(...))));
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed, use \Shopware\Core\Checkout\Cart\Tax\IntraCommunityTaxResolver::isIntraCommunityDelivery() and ::isReverseCharge() instead
     *
     * @param array<string, mixed> $config
     */
    protected function isAllowIntraCommunityDelivery(array $config, OrderEntity $order): bool
    {
        Feature::triggerDeprecationOrThrow('v6.8.0.0', Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.8.0.0'));

        if (($config['displayAdditionalNoteDelivery'] ?? false) === false) {
            return false;
        }

        $customerType = $order->getOrderCustomer()?->getCustomer()?->getAccountType();
        if ($customerType !== CustomerEntity::ACCOUNT_TYPE_BUSINESS) {
            return false;
        }

        $orderDelivery = $order->getPrimaryOrderDelivery();

        if (!Feature::isActive('v6.8.0.0')) {
            $orderDelivery = $order->getDeliveries()?->first();
        }

        if (!$orderDelivery) {
            return false;
        }

        $shippingAddress = $orderDelivery->getShippingOrderAddress();
        $country = $shippingAddress?->getCountry();
        if ($country === null) {
            return false;
        }

        $isCompanyTaxFree = $country->getCompanyTax()->getEnabled();
        $isPartOfEu = $country->getIsEu();

        return $isCompanyTaxFree && $isPartOfEu;
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed, use \Shopware\Core\Checkout\Cart\Tax\IntraCommunityTaxResolver::isIntraCommunityDelivery() instead
     */
    protected function isValidVat(OrderEntity $order, ValidatorInterface $validator): bool
    {
        Feature::triggerDeprecationOrThrow('v6.8.0.0', Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.8.0.0'));

        $customerType = $order->getOrderCustomer()?->getCustomer()?->getAccountType();
        if ($customerType !== CustomerEntity::ACCOUNT_TYPE_BUSINESS) {
            return false;
        }

        $orderDelivery = $order->getPrimaryOrderDelivery();
        if (!Feature::isActive('v6.8.0.0')) {
            $orderDelivery = $order->getDeliveries()?->first();
        }

        if (!$orderDelivery) {
            return false;
        }

        $country = $orderDelivery->getShippingOrderAddress()?->getCountry();
        if ($country === null) {
            return false;
        }

        if ($country->getCheckVatIdPattern() === false) {
            return true;
        }

        $vatIds = $order->getOrderCustomer()?->getVatIds();
        if (!\is_array($vatIds)) {
            return false;
        }

        $violations = $validator->validate($vatIds, [
            new NotBlank(),
            new CustomerVatIdentification(countryId: $country->getId()),
        ]);

        return $violations->count() === 0;
    }
}
