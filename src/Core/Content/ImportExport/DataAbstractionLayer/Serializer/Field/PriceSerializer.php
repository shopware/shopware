<?php declare(strict_types=1);

namespace Shopware\Core\Content\ImportExport\DataAbstractionLayer\Serializer\Field;

use Shopware\Core\Content\ImportExport\DataAbstractionLayer\Serializer\SerializerRegistry;
use Shopware\Core\Content\ImportExport\Struct\Config;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\PriceField;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\Price;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Struct\Struct;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\Currency\CurrencyCollection;
use Symfony\Contracts\Service\ResetInterface;

#[Package('fundamentals@after-sales')]
class PriceSerializer extends FieldSerializer implements ResetInterface
{
    /**
     * @var array<string, string>
     */
    private array $currencyIsoCache = [];

    /**
     * @var array<string, string|null>
     */
    private array $currencyIdCache = [];

    /**
     * @param EntityRepository<CurrencyCollection> $currencyRepository
     *
     * @internal
     */
    public function __construct(private readonly EntityRepository $currencyRepository)
    {
    }

    public function serialize(Config $config, Field $entity, $prices): iterable
    {
        if (!$prices) {
            return;
        }

        $context = Context::createDefaultContext();

        $isoPrices = [];
        foreach ($prices as $price) {
            $price = $price instanceof Struct ? $price->jsonSerialize() : $price;
            $currencyId = $price['currencyId'];
            $currency = $this->mapToCurrencyIso($currencyId, $context);

            foreach (['listPrice', 'regulationPrice'] as $nestedPrice) {
                if (isset($price[$nestedPrice]) && $price[$nestedPrice] instanceof Struct) {
                    $price[$nestedPrice] = $price[$nestedPrice]->jsonSerialize();
                }
            }

            $isoPrices[$currency] = $price;
            if ($currencyId === Defaults::CURRENCY) {
                $isoPrices['DEFAULT'] = $isoPrices[$currency];
            }
        }

        yield $entity->getPropertyName() => $isoPrices;
    }

    /**
     * @return array<string, array<string, mixed>>|null
     */
    public function deserialize(Config $config, Field $field, $record): ?array
    {
        $prices = [];

        if (!\is_array($record)) {
            return null;
        }

        $context = Context::createDefaultContext();

        foreach ($record as $currencyIso => $price) {
            $currency = $this->getCurrencyIdFromIso($currencyIso, $context);

            if ($currency === null || !$this->isValidPrice($price)) {
                continue;
            }

            $listPrice = null;
            if (isset($price['listPrice']) && $this->isValidPrice($price['listPrice'])) {
                $listPrice = new Price($currency, (float) $price['listPrice']['net'], (float) $price['listPrice']['gross'], (bool) ($price['listPrice']['linked'] ?? false));
            }

            $regulationPrice = null;
            if (isset($price['regulationPrice']) && $this->isValidPrice($price['regulationPrice'])) {
                $regulationPrice = new Price($currency, (float) $price['regulationPrice']['net'], (float) $price['regulationPrice']['gross'], (bool) ($price['regulationPrice']['linked'] ?? false));
            }

            $priceStruct = new Price($currency, (float) $price['net'], (float) $price['gross'], (bool) ($price['linked'] ?? false), $listPrice, null, $regulationPrice);
            $prices[$currency] = $priceStruct->jsonSerialize();

            foreach (['listPrice', 'regulationPrice'] as $nestedPrice) {
                if (isset($prices[$currency][$nestedPrice]) && $prices[$currency][$nestedPrice] instanceof Price) {
                    $prices[$currency][$nestedPrice] = $prices[$currency][$nestedPrice]->jsonSerialize();
                }
            }
        }

        if ($prices === []) {
            return null;
        }

        return $prices;
    }

    public function supports(Field $field): bool
    {
        return $field instanceof PriceField
            || ($field instanceof JsonField && $field->getPropertyName() === 'price');
    }

    public function setRegistry(SerializerRegistry $serializerRegistry): void
    {
    }

    public function reset(): void
    {
        $this->currencyIsoCache = [];
        $this->currencyIdCache = [];
    }

    /**
     * @param array<string, mixed> $price
     */
    private function isValidPrice(array $price): bool
    {
        return filter_var($price['net'] ?? null, \FILTER_VALIDATE_FLOAT) !== false
            && filter_var($price['gross'] ?? null, \FILTER_VALIDATE_FLOAT) !== false;
    }

    private function mapToCurrencyIso(string $currencyId, Context $context): string
    {
        if (isset($this->currencyIsoCache[$currencyId])) {
            return $this->currencyIsoCache[$currencyId];
        }

        $currency = $this->currencyRepository
            ->search(new Criteria([$currencyId]), $context)
            ->getEntities()
            ->first();

        return $this->currencyIsoCache[$currencyId] = $currency ? $currency->getIsoCode() : $currencyId;
    }

    private function getCurrencyIdFromIso(string $iso, Context $context): ?string
    {
        if ($iso === 'DEFAULT') {
            return Defaults::CURRENCY;
        }

        if (\array_key_exists($iso, $this->currencyIdCache)) {
            return $this->currencyIdCache[$iso];
        }

        if (Uuid::isValid($iso)) {
            $criteria = new Criteria([$iso]);
        } else {
            $criteria = (new Criteria())->addFilter(new EqualsFilter('isoCode', $iso));
        }

        return $this->currencyIdCache[$iso] = $this->currencyRepository->searchIds($criteria, $context)->firstId();
    }
}
