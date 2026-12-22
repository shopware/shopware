<?php declare(strict_types=1);

namespace Shopware\Core\System\Tax\Aggregate\TaxRule;

use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;
use Shopware\Core\Framework\Deprecation\BCChange\ReturnTypeWidening;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\Country\CountryEntity;
use Shopware\Core\System\Tax\Aggregate\TaxRuleType\TaxRuleTypeEntity;
use Shopware\Core\System\Tax\TaxEntity;

/**
 * @phpstan-type TaxRuleData array{states?: list<string>, zipCode?: string, fromZipCode?: string, toZipCode?: string}
 */
#[Package('checkout')]
class TaxRuleEntity extends Entity
{
    use EntityIdTrait;

    protected string $taxId;

    protected ?TaxEntity $tax = null;

    protected string $countryId;

    protected ?CountryEntity $country = null;

    protected string $taxRuleTypeId;

    protected ?TaxRuleTypeEntity $type = null;

    protected float $taxRate;

    /**
     * @var TaxRuleData|null
     */
    protected ?array $data = null;

    protected ?\DateTimeInterface $activeFrom = null;

    protected ?float $shippedTaxRate = null;

    protected ?\DateTimeInterface $shippedAt = null;

    protected ?\DateTimeInterface $shippedReviewedAt = null;

    public function getTaxId(): string
    {
        return $this->taxId;
    }

    public function setTaxId(string $taxId): void
    {
        $this->taxId = $taxId;
    }

    public function getTax(): ?TaxEntity
    {
        return $this->tax;
    }

    public function setTax(?TaxEntity $tax): void
    {
        $this->tax = $tax;
    }

    public function getCountryId(): string
    {
        return $this->countryId;
    }

    public function setCountryId(string $countryId): void
    {
        $this->countryId = $countryId;
    }

    public function getCountry(): ?CountryEntity
    {
        return $this->country;
    }

    public function setCountry(?CountryEntity $country): void
    {
        $this->country = $country;
    }

    public function getTaxRuleTypeId(): string
    {
        return $this->taxRuleTypeId;
    }

    public function setTaxRuleTypeId(string $taxRuleTypeId): void
    {
        $this->taxRuleTypeId = $taxRuleTypeId;
    }

    #[ReturnTypeWidening(version: 'v6.8.0', newType: '?' . TaxRuleTypeEntity::class)]
    public function getType(): TaxRuleTypeEntity
    {
        /** @deprecated tag:v6.8.0 - remove this fallback condition */
        if ($this->type === null) {
            return new TaxRuleTypeEntity();
        }

        return $this->type;
    }

    public function setType(TaxRuleTypeEntity $type): void
    {
        $this->type = $type;
    }

    public function getTaxRate(): float
    {
        return $this->taxRate;
    }

    public function setTaxRate(float $taxRate): void
    {
        $this->taxRate = $taxRate;
    }

    /**
     * @return TaxRuleData|null
     */
    public function getData(): ?array
    {
        return $this->data;
    }

    /**
     * @param TaxRuleData|null $data
     */
    public function setData(?array $data): void
    {
        $this->data = $data;
    }

    public function getActiveFrom(): ?\DateTimeInterface
    {
        return $this->activeFrom;
    }

    public function setActiveFrom(?\DateTimeInterface $activeFrom): void
    {
        $this->activeFrom = $activeFrom;
    }

    public function getShippedTaxRate(): ?float
    {
        return $this->shippedTaxRate;
    }

    public function setShippedTaxRate(?float $shippedTaxRate): void
    {
        $this->shippedTaxRate = $shippedTaxRate;
    }

    public function getShippedAt(): ?\DateTimeInterface
    {
        return $this->shippedAt;
    }

    public function setShippedAt(?\DateTimeInterface $shippedAt): void
    {
        $this->shippedAt = $shippedAt;
    }

    public function getShippedReviewedAt(): ?\DateTimeInterface
    {
        return $this->shippedReviewedAt;
    }

    public function setShippedReviewedAt(?\DateTimeInterface $shippedReviewedAt): void
    {
        $this->shippedReviewedAt = $shippedReviewedAt;
    }
}
