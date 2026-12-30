<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Document\Zugferd;

use horstoeko\zugferd\codelists\ZugferdAllowanceCodes;
use horstoeko\zugferd\codelists\ZugferdChargeCodes;
use horstoeko\zugferd\codelists\ZugferdDutyTaxFeeCategories;
use horstoeko\zugferd\codelists\ZugferdInvoiceType;
use horstoeko\zugferd\codelists\ZugferdReferenceCodeQualifiers;
use horstoeko\zugferd\codelists\ZugferdSchemeIdentifiers;
use horstoeko\zugferd\codelists\ZugferdUnitCodes;
use horstoeko\zugferd\ZugferdDocumentBuilder;
use horstoeko\zugferd\ZugferdSettings;
use Shopware\Core\Checkout\Cart\Price\AmountCalculator;
use Shopware\Core\Checkout\Cart\Price\CashRounding;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\CartPrice;
use Shopware\Core\Checkout\Cart\Price\Struct\PriceCollection;
use Shopware\Core\Checkout\Cart\Tax\PercentageTaxRuleBuilder;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTax;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\TaxCalculator;
use Shopware\Core\Checkout\Document\DocumentConfiguration;
use Shopware\Core\Checkout\Document\DocumentException;
use Shopware\Core\Checkout\DocumentV2\Template\View\TaxExemptionView;
use Shopware\Core\Checkout\Order\Aggregate\OrderAddress\OrderAddressEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderCustomer\OrderCustomerEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderDelivery\OrderDeliveryCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderLineItem\OrderLineItemEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Promotion\Aggregate\PromotionDiscount\PromotionDiscountEntity;
use Shopware\Core\Framework\DataAbstractionLayer\Pricing\CashRoundingConfig;
use Shopware\Core\Framework\Deprecation\BCChange\ExperimentalReplacement;
use Shopware\Core\Framework\Deprecation\BCChange\NewRequiredParameter;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Util\FloatComparator;
use Shopware\Core\System\SalesChannel\SalesChannelDefinition;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Mapping\Factory\LazyLoadingMetadataFactory;
use Symfony\Component\Validator\Mapping\Factory\MetadataFactoryInterface;
use Symfony\Component\Validator\Mapping\Loader\LoaderChain;
use Symfony\Component\Validator\Mapping\Loader\YamlFileLoader;
use Symfony\Component\Validator\Validation;

#[Package('after-sales')]
#[ExperimentalReplacement(
    version: 'v6.9.0',
    feature: 'DOCUMENT_GENERATION_REWORK',
    description: 'ZUGFeRD XML is produced by the DocumentV2 XML renderer without a public builder API.',
)]
class ZugferdDocument
{
    public const CHARGE_AMOUNT = 'chargeAmount';
    public const LINE_TOTAL_AMOUNT = 'lineTotalAmount';
    public const ALLOWANCE_AMOUNT = 'allowanceAmount';

    /**
     * BT-146 is written per billed unit, so the price base quantity (BT-149) must be 1,
     * otherwise the PEPPOL-EN16931-R120 line amount calculation breaks.
     */
    private const PRICE_BASIS_QUANTITY = 1;

    /**
     * EN16931 caps most amounts at 2 decimals but exempts the unit price (BT-146):
     * "Unit price amount does not set restrictions on number of decimals, as contrast to the Amount type"
     * (https://docs.peppol.eu/poacc/billing/3.0/bis/#_unit_price_amount).
     * 2 decimals violate PEPPOL-EN16931-R120 (slack 0.02) once the rounding error
     * of the net unit price multiplies with higher quantities.
     */
    private const UNIT_PRICE_DECIMALS = 4;

    private const UNIT_PRICE_NODE_PATH = '/rsm:CrossIndustryInvoice/rsm:SupplyChainTradeTransaction/ram:IncludedSupplyChainTradeLineItem/ram:SpecifiedLineTradeAgreement/ram:NetPriceProductTradePrice/ram:ChargeAmount';

    /**
     * @deprecated tag:v6.8.0 - Will be removed. Use mappedPrices instead
     */
    protected float $chargeAmount = 0.0;

    /**
     * @deprecated tag:v6.8.0 - Will be removed. Use mappedPrices instead
     */
    protected float $lineTotalAmount = 0.0;

    /**
     * @deprecated tag:v6.8.0 - Will be removed. Use mappedPrices instead
     */
    protected float $allowanceAmount = 0.0;

    protected float $paidAmount = 0.0;

    protected bool $allowNegativeProductLineItems = false;

    private string $currentDocumentType = ZugferdInvoiceType::INVOICE;

    /**
     * @var array{chargeAmount: CalculatedPrice[], lineTotalAmount: CalculatedPrice[], allowanceAmount: CalculatedPrice[]}
     */
    private array $mappedPrices = [
        self::CHARGE_AMOUNT => [],
        self::LINE_TOTAL_AMOUNT => [],
        self::ALLOWANCE_AMOUNT => [],
    ];

    /**
     * @var array<string, MetadataFactoryInterface>
     */
    private static array $metadataFactories = [];

    private ?CartPrice $taxPrice = null;

    /**
     * @param TaxExemptionView|null $taxExemption internal - the exemption the whole document states; without one, every position keeps the category of its tax rate
     */
    public function __construct(
        protected readonly ZugferdDocumentBuilder $zugferdBuilder,
        protected readonly bool $isGross = false,
        private readonly ?TaxExemptionView $taxExemption = null,
    ) {
        ZugferdSettings::addSpecialDecimalPlacesMap(
            self::UNIT_PRICE_NODE_PATH,
            self::UNIT_PRICE_DECIMALS
        );
    }

    #[NewRequiredParameter(version: 'v6.8.0', parameterName: 'calculator', parameterType: AmountCalculator::class)]
    public function getContent(OrderEntity $order/* , AmountCalculator $calculator */): string
    {
        $calculator = func_get_arg(1);
        if (!$calculator instanceof AmountCalculator) {
            Feature::triggerDeprecationOrThrow('v6.8.0.0', 'New required parameter $calculator missing');

            $calculator = new AmountCalculator(
                new CashRounding(),
                new PercentageTaxRuleBuilder(),
                new TaxCalculator()
            );
        }

        $this->summary($order, $calculator);
        $validation = $this->validateDocument();
        if ($validation->count()) {
            $errors = [];
            foreach ($validation as $error) {
                $errors[$error->getPropertyPath()][] = (string) $error->getMessage();
            }

            throw DocumentException::electronicInvoiceViolation($validation->count(), $errors);
        }

        return $this->zugferdBuilder->getContent();
    }

    public function withBuyerInformation(OrderCustomerEntity $customer, OrderAddressEntity $billingAddress): self
    {
        $personName = trim($customer->getFirstName() . ' ' . $customer->getLastName());
        $company = trim($customer->getCompany() ?? '');
        $customerName = match (true) {
            $company === '' => $personName,
            $personName === '' || $personName === $company => $company,
            default => $personName . ' - ' . $company,
        };

        $replace = $billingAddress->getCountry()?->getIso() . '-';
        $countryStateCode = $billingAddress->getCountryState()?->getShortCode() ?? '';
        if (\str_starts_with($countryStateCode, $replace)) {
            $countryStateCode = \substr($countryStateCode, \strlen($replace));
        }

        $this->zugferdBuilder
            ->setDocumentBuyer($customerName, $customer->getCustomerNumber())
            ->setDocumentBuyerCommunication('EM', $customer->getEmail())
            ->setDocumentBuyerAddress(
                $billingAddress->getStreet(),
                $billingAddress->getAdditionalAddressLine1(),
                $billingAddress->getAdditionalAddressLine2(),
                $billingAddress->getZipcode(),
                $billingAddress->getCity(),
                $billingAddress->getCountry()?->getIso(),
                $countryStateCode
            );

        if ($this->taxExemption === null) {
            return $this;
        }

        $deliveryAddress = $this->taxExemption->deliveryAddress;

        $this->zugferdBuilder->addDocumentBuyerTaxRegistration(ZugferdReferenceCodeQualifiers::VAT_REGI_NUMB, $this->taxExemption->buyerVatId);

        if ($deliveryAddress === null) {
            return $this;
        }

        $this->zugferdBuilder
            ->setDocumentShipTo()
            ->setDocumentShipToAddress(
                lineOne: $deliveryAddress->getStreet(),
                postCode: $deliveryAddress->getZipcode(),
                city: $deliveryAddress->getCity(),
                country: $deliveryAddress->getCountry()?->getIso(),
            );

        return $this;
    }

    public function withBuyerReference(string $reference): self
    {
        $this->zugferdBuilder->setDocumentBuyerReference($reference);

        return $this;
    }

    public function withInvoiceReference(string $reference, ?\DateTimeInterface $issueDate = null): self
    {
        $this->zugferdBuilder->addDocumentInvoiceReferencedDocument(
            $reference,
            null,
            $issueDate
        );

        return $this;
    }

    public function withSellerInformation(DocumentConfiguration $documentConfig): self
    {
        $sellerAddress = [
            'lineOne' => $documentConfig->getCompanyStreet(),
            'postCode' => $documentConfig->getCompanyZipcode(),
            'city' => $documentConfig->getCompanyCity(),
            'country' => $documentConfig->getCompanyCountry()?->getIso(),
        ];

        $documentDate = $documentConfig->getDocumentDate();
        $baseDate = $documentDate !== null && $documentDate !== ''
            ? new \DateTime($documentDate)
            : \DateTime::createFromImmutable(Clock::get()->now());

        $this->zugferdBuilder
            ->addDocumentPaymentTerm(null, $baseDate->modify($documentConfig->getPaymentDueDate() ?: '+30 days'))
            ->setDocumentSeller($documentConfig->getCompanyName() ?? '')
            ->addDocumentSellerTaxRegistration(ZugferdReferenceCodeQualifiers::FISC_NUMB, $documentConfig->getTaxNumber())
            ->addDocumentSellerTaxRegistration(ZugferdReferenceCodeQualifiers::VAT_REGI_NUMB, $documentConfig->getVatId())
            ->setDocumentSellerAddress(...$sellerAddress)
            ->setDocumentSellerCommunication('EM', $documentConfig->getCompanyEmail())
            ->setDocumentSellerContact(
                $documentConfig->getExecutiveDirector(),
                null,
                $documentConfig->getCompanyPhone(),
                null,
                $documentConfig->getCompanyEmail()
            );

        return $this;
    }

    public function withProductLineItem(OrderLineItemEntity $lineItem, string $parentPosition): self
    {
        $price = $lineItem->getPrice();
        $tax = $price?->getCalculatedTaxes()?->first();
        $product = $lineItem->getProduct();

        if ($price === null) {
            throw DocumentException::generationError('Price can\'t be null: ' . $lineItem->getLabel());
        }

        $totalNet = $this->getPriceWithFallback($tax, $price);

        if (!$this->allowNegativeProductLineItems && $totalNet < 0) {
            throw DocumentException::generationError('Price can\'t be negative: ' . $lineItem->getLabel());
        }

        $this->addMappedPrice(self::LINE_TOTAL_AMOUNT, $price);
        if (!Feature::isActive('v6.8.0.0')) {
            $this->addLineTotalAmount($totalNet);
        }

        $unitCode = $this->getUnitCode($lineItem);

        $this->zugferdBuilder
            ->addNewPosition($parentPosition . $lineItem->getPosition())
            ->setDocumentPositionNetPrice(
                \round($totalNet / $lineItem->getQuantity(), self::UNIT_PRICE_DECIMALS),
                self::PRICE_BASIS_QUANTITY,
                $unitCode
            )
            ->setDocumentPositionQuantity($lineItem->getQuantity(), $unitCode)
            ->addDocumentPositionTax($this->getTaxCode($tax), 'VAT', $tax?->getTaxRate() ?? 0.0)
            ->setDocumentPositionLineSummation($totalNet)
            ->setDocumentPositionProductDetails(
                $lineItem->getLabel(),
                '',
                $product?->getProductNumber(),
                globalIDType: ZugferdSchemeIdentifiers::ISO_6523_0160,
                globalID: $product?->getEan(),
                brandName: $product?->getManufacturer()?->getName()
            );

        return $this;
    }

    public function withDiscountItem(OrderLineItemEntity $lineItem): self
    {
        if ($lineItem->getPrice() === null) {
            return $this;
        }

        if (FloatComparator::equals($lineItem->getPrice()->getTotalPrice(), 0.0)) {
            return $this;
        }

        $discountValue = (float) ($lineItem->getPayload()['value'] ?? 0);
        $isPercentage = (($lineItem->getPayload()['discountType'] ?? null) === PromotionDiscountEntity::TYPE_PERCENTAGE)
            && (abs($lineItem->getTotalPrice()) !== (float) ($lineItem->getPayload()['maxValue'] ?? null));

        $isCharge = $lineItem->getPrice()->getUnitPrice() >= 0;
        $type = $isCharge ? self::CHARGE_AMOUNT : self::ALLOWANCE_AMOUNT;
        $this->addMappedPrice($type, $lineItem->getPrice());

        $allowanceCharge = [
            'isCharge' => $isCharge,
            'taxTypeCode' => 'VAT',
            'calculationPercent' => $isPercentage ? $discountValue : null,
            'reasonCode' => $isCharge ? null : ZugferdAllowanceCodes::DISCOUNT,
            'reason' => $lineItem->getReferencedId() ?? $lineItem->getLabel(),
        ];

        $calculatedTaxes = $lineItem->getPrice()->getCalculatedTaxes();

        foreach ($this->normalizeCalculatedTaxes($calculatedTaxes) as $calculatedTax) {
            $actualAmount = $this->getPriceWithFallback($calculatedTax, $lineItem->getPrice());

            if (!Feature::isActive('v6.8.0.0')) {
                if ($isCharge) {
                    $this->addChargeAmount($actualAmount);
                } else {
                    $this->addAllowanceAmount($actualAmount);
                }
            }

            $this->zugferdBuilder->addDocumentAllowanceCharge(
                ...[
                    ...$allowanceCharge,
                    'actualAmount' => abs($actualAmount),
                    'taxCategoryCode' => $this->getTaxCode($calculatedTax),
                    'rateApplicablePercent' => $calculatedTax?->getTaxRate() ?? 0.0,
                    'basisAmount' => $this->getPercentageBasisAmount($isPercentage, $discountValue, $actualAmount),
                ]
            );
        }

        return $this;
    }

    public function withDocumentInformation(
        string $documentDate,
        string $documentNumber,
        string $isoCode,
        string $documentType
    ): self {
        $this->currentDocumentType = $documentType;

        $this->zugferdBuilder->setDocumentInformation(
            $documentNumber,
            $documentType,
            new \DateTime($documentDate),
            $isoCode,
        );

        return $this;
    }

    public function withDocumentSupplyChainEvent(\DateTime $deliveryDate): self
    {
        $this->zugferdBuilder->setDocumentSupplyChainEvent($deliveryDate);

        return $this;
    }

    public function withGeneralOrderData(
        ?\DateTime $deliveryDate,
        string $documentDate,
        string $documentNumber,
        string $isoCode,
    ): self {
        $this->currentDocumentType = ZugferdInvoiceType::INVOICE;

        $this->zugferdBuilder
            ->setDocumentInformation($documentNumber, ZugferdInvoiceType::INVOICE, new \DateTime($documentDate), $isoCode)
            ->setDocumentSupplyChainEvent($deliveryDate);

        return $this;
    }

    public function withDelivery(OrderDeliveryCollection $deliveries): self
    {
        foreach ($deliveries as $delivery) {
            $shippingCosts = $delivery->getShippingCosts();

            if (FloatComparator::equals($shippingCosts->getTotalPrice(), 0.0)) {
                continue;
            }

            $isCorrectionDocument = $this->currentDocumentType === ZugferdInvoiceType::CORRECTION;
            $isCharge = !$isCorrectionDocument || $shippingCosts->getTotalPrice() > 0.0;

            $this->addMappedPrice(
                $isCharge ? self::CHARGE_AMOUNT : self::ALLOWANCE_AMOUNT,
                $shippingCosts
            );

            $calculatedTaxes = $shippingCosts->getCalculatedTaxes();

            foreach ($this->normalizeCalculatedTaxes($calculatedTaxes) as $calculatedTax) {
                $actualAmount = $this->getPriceWithFallback($calculatedTax, $shippingCosts);

                if (!Feature::isActive('v6.8.0.0')) {
                    if ($isCharge) {
                        $this->addChargeAmount(abs($actualAmount));
                    } else {
                        $this->addAllowanceAmount(abs($actualAmount));
                    }
                }

                $this->zugferdBuilder->addDocumentAllowanceCharge(
                    abs($actualAmount),
                    $isCharge,
                    $this->getTaxCode($calculatedTax),
                    'VAT',
                    $calculatedTax?->getTaxRate() ?? 0.0,
                    reasonCode: $this->getDeliveryReasonCode($isCharge, $this->currentDocumentType),
                    reason: $this->getDeliveryReason($isCharge, $this->currentDocumentType)
                );
            }
        }

        return $this;
    }

    public function withTaxes(CartPrice $price): self
    {
        $this->taxPrice = $price;

        if ($price->getTaxStatus() === CartPrice::TAX_STATE_FREE) {
            $this->zugferdBuilder->addDocumentTax(
                $this->getTaxCode(null),
                'VAT',
                $price->getTotalPrice(),
                0,
                0,
                $this->taxExemption?->taxCategory->exemptionReason(),
                $this->taxExemption?->taxCategory->exemptionReasonCode(),
            );

            return $this;
        }

        foreach ($price->getCalculatedTaxes() as $tax) {
            $this->zugferdBuilder->addDocumentTax(
                $this->getTaxCode($tax),
                'VAT',
                $this->getPriceWithFallback($tax),
                $tax->getTax(),
                $tax->getTaxRate()
            );
        }

        return $this;
    }

    public function withPaidAmount(float $amount): void
    {
        $this->paidAmount = $amount;
    }

    public function getBuilder(): ZugferdDocumentBuilder
    {
        return $this->zugferdBuilder;
    }

    public function allowNegativeProductLineItems(): self
    {
        $this->allowNegativeProductLineItems = true;

        return $this;
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed. Use addMappedPrice instead
     */
    protected function addChargeAmount(float $chargeAmount): void
    {
        Feature::triggerDeprecationOrThrow('v6.8.0.0', 'Method and parameter will be removed. Use addMappedPrice instead.');

        $this->chargeAmount += $chargeAmount;
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed. Use addMappedPrice instead
     */
    protected function addLineTotalAmount(float $lineTotalAmount): void
    {
        Feature::triggerDeprecationOrThrow('v6.8.0.0', 'Method and parameter will be removed. Use addMappedPrice instead.');

        $this->lineTotalAmount += $lineTotalAmount;
    }

    /**
     * @deprecated tag:v6.8.0 - Will be removed. Use addMappedPrice instead
     */
    protected function addAllowanceAmount(float $allowanceAmount): void
    {
        Feature::triggerDeprecationOrThrow('v6.8.0.0', 'Method and parameter will be removed. Use addMappedPrice instead.');

        $this->allowanceAmount += $allowanceAmount;
    }

    /**
     * @deprecated tag:v6.8.0 - Use getPriceWithFallback instead
     */
    protected function getPrice(CalculatedTax $tax): float
    {
        Feature::triggerDeprecationOrThrow(
            'v6.8.0.0',
            Feature::deprecatedMethodMessage(self::class, __METHOD__, 'v6.8.0.0', 'getPriceWithFallback')
        );

        $price = $tax->getPrice();

        if ($this->isGross) {
            $price -= $tax->getTax();
        }

        return $price;
    }

    protected function getPriceWithFallback(?CalculatedTax $tax, ?CalculatedPrice $fallbackPrice = null): float
    {
        $tax = $tax ?? $fallbackPrice?->getCalculatedTaxes()?->first();

        if ($tax === null) {
            return $fallbackPrice?->getTotalPrice() ?? 0.0;
        }

        $price = $tax->getPrice();
        if ($this->isGross) {
            $price -= $tax->getTax();
        }

        return $price;
    }

    protected function addMappedPrice(string $type, CalculatedPrice $price): void
    {
        if (!\array_key_exists($type, $this->mappedPrices)) {
            return;
        }

        $this->mappedPrices[$type][] = $price;
    }

    /**
     * Yields the calculated taxes to emit an allowance/charge group for, falling back to a single
     * untaxed group (rate 0.0) when the price carries no calculated taxes.
     *
     * @return list<CalculatedTax|null>
     */
    protected function normalizeCalculatedTaxes(CalculatedTaxCollection $calculatedTaxes): array
    {
        if ($calculatedTaxes->count() <= 0) {
            return [null];
        }

        return array_values($calculatedTaxes->getElements());
    }

    protected function getTaxCode(?CalculatedTax $tax): string
    {
        if ($this->taxExemption !== null) {
            return $this->taxExemption->taxCategory->value;
        }

        return match ($tax?->getTaxRate() ?? 0.0) {
            0.0 => ZugferdDutyTaxFeeCategories::ZERO_RATED_GOODS,
            default => ZugferdDutyTaxFeeCategories::STANDARD_RATE,
        };
    }

    protected function getDeliveryReasonCode(bool $isCharge, string $documentType): string
    {
        if ($documentType !== ZugferdInvoiceType::CORRECTION) {
            return ZugferdChargeCodes::DELIVERY;
        }

        if ($isCharge) {
            return ZugferdChargeCodes::RETURN_HANDLING;
        }

        return ZugferdAllowanceCodes::DISCOUNT;
    }

    protected function getDeliveryReason(bool $isCharge, string $documentType): string
    {
        if ($documentType !== ZugferdInvoiceType::CORRECTION) {
            return 'Delivery';
        }

        if ($isCharge) {
            return 'Return handling';
        }

        return 'Delivery refund';
    }

    private function validateDocument(): ConstraintViolationListInterface
    {
        $profileName = (string) $this->zugferdBuilder->getProfileDefinitionParameter('name');
        $metadataFactory = self::$metadataFactories[$profileName] ??= self::createMetadataFactory($profileName);

        $validator = Validation::createValidatorBuilder()
            ->setMetadataFactory($metadataFactory)
            ->getValidator();

        $invoiceObject = (new \ReflectionMethod($this->zugferdBuilder, 'getInvoiceObject'))
            ->getClosure($this->zugferdBuilder)();

        return $validator->validate($invoiceObject, null, ['xsd_rules']);
    }

    private static function createMetadataFactory(string $profileName): MetadataFactoryInterface
    {
        $validationDir = ZugferdSettings::getValidationDirectory() . '/' . $profileName;
        $loaders = [];

        $finder = (new Finder())->files()->name('*.yml')->in($validationDir);
        foreach ($finder as $file) {
            $loaders[] = new YamlFileLoader($file->getPathname());
        }

        return new LazyLoadingMetadataFactory(new LoaderChain($loaders));
    }

    private function getUnitCode(OrderLineItemEntity $lineItem): string
    {
        $payload = $lineItem->getPayload() ?? [];
        $uneceCode = $payload['uneceCode'] ?? null;
        $purchaseUnit = $payload['purchaseUnit'] ?? null;

        if (!\is_string($uneceCode) || $uneceCode === '') {
            return ZugferdUnitCodes::REC20_PIECE;
        }

        if (\is_numeric($purchaseUnit) && !FloatComparator::equals((float) $purchaseUnit, 1.0)) {
            return ZugferdUnitCodes::REC20_PIECE;
        }

        return $uneceCode;
    }

    private function getPercentageBasisAmount(bool $isPercentage, float $discountValue, float $actualAmount): ?float
    {
        if (!$isPercentage || $discountValue === 0.0) {
            return null;
        }

        return round(abs($actualAmount) * 100 / $discountValue, 2);
    }

    private function summary(OrderEntity $order, AmountCalculator $calculator): void
    {
        if ($this->paidAmount > $order->getAmountTotal() && !$this->allowNegativeProductLineItems) {
            throw DocumentException::generationError('Paid amount is greater than order total amount.');
        }

        $lineAmounts = $this->sumNetAmountsByTaxRate(self::LINE_TOTAL_AMOUNT, $order, $calculator);
        $chargeAmounts = $this->sumNetAmountsByTaxRate(self::CHARGE_AMOUNT, $order, $calculator);
        $allowanceAmounts = $this->sumNetAmountsByTaxRate(self::ALLOWANCE_AMOUNT, $order, $calculator);

        $roundingDifferences = $this->addRoundingDifferences($order, $lineAmounts, $chargeAmounts, $allowanceAmounts);

        $lineTotal = array_sum($lineAmounts);
        $chargeAmount = abs(array_sum($chargeAmounts)) + $roundingDifferences['charge'];
        $allowanceAmount = abs(array_sum($allowanceAmounts)) + $roundingDifferences['allowance'];

        if ($order->getAmountTotal() >= 0.0) {
            $lineTotal = abs($lineTotal);
        }

        // Add up the amounts with the two decimals they are written with, a cash rounding difference goes into the rounding amount.
        $taxTotalAmount = $this->taxPrice === null
            ? round($order->getAmountTotal() - $order->getAmountNet(), 2)
            : array_sum($this->taxPrice->getCalculatedTaxes()->map(static fn (CalculatedTax $tax): float => round($tax->getTax(), 2)));
        $grandTotalAmount = round($order->getAmountNet(), 2) + $taxTotalAmount;
        $roundingAmount = round($order->getAmountTotal(), 2) - $grandTotalAmount;

        $this->zugferdBuilder
            ->setDocumentSummation(
                $grandTotalAmount,
                $order->getAmountTotal() - $this->paidAmount,
                $lineTotal,
                $chargeAmount,
                $allowanceAmount,
                $order->getAmountNet(),
                $taxTotalAmount,
                $order->getAmountNet() - $lineTotal - $chargeAmount + $allowanceAmount + $roundingAmount,
                $this->paidAmount
            );
    }

    /**
     * @param array<array-key, float> $lineAmounts
     * @param array<array-key, float> $chargeAmounts
     * @param array<array-key, float> $allowanceAmounts
     *
     * @return array{charge: float, allowance: float}
     */
    private function addRoundingDifferences(OrderEntity $order, array $lineAmounts, array $chargeAmounts, array $allowanceAmounts): array
    {
        $roundingDifferences = ['charge' => 0.0, 'allowance' => 0.0];

        if ($this->taxPrice === null || $order->getTaxCalculationType() !== SalesChannelDefinition::CALCULATION_TYPE_VERTICAL) {
            return $roundingDifferences;
        }

        $maxRoundingErrorPerPrice = 0.5 / 10 ** ($order->getItemRounding()?->getDecimals() ?? 2);

        foreach ($this->taxPrice->getCalculatedTaxes() as $tax) {
            $rate = (string) $tax->getTaxRate();
            $documentNet = ($lineAmounts[$rate] ?? 0.0) + abs($chargeAmounts[$rate] ?? 0.0) - abs($allowanceAmounts[$rate] ?? 0.0);
            $difference = round($this->getPriceWithFallback($tax) - $documentNet, 2);
            $maxRoundingDifference = $maxRoundingErrorPerPrice * ($this->countMappedPricesWithTaxRate($tax->getTaxRate()) + 1);

            if (FloatComparator::equals($difference, 0.0) || FloatComparator::greaterThan(abs($difference), $maxRoundingDifference)) {
                continue;
            }

            $isCharge = $difference > 0.0;

            $this->zugferdBuilder->addDocumentAllowanceCharge(
                abs($difference),
                $isCharge,
                $this->getTaxCode($tax),
                'VAT',
                $tax->getTaxRate(),
                reason: 'Rounding difference'
            );

            $roundingDifferences[$isCharge ? 'charge' : 'allowance'] += abs($difference);
        }

        return $roundingDifferences;
    }

    private function countMappedPricesWithTaxRate(float $taxRate): int
    {
        $count = 0;

        foreach ($this->mappedPrices as $prices) {
            foreach ($prices as $price) {
                foreach ($price->getCalculatedTaxes() as $tax) {
                    if (FloatComparator::equals($tax->getTaxRate(), $taxRate)) {
                        ++$count;
                    }
                }
            }
        }

        return $count;
    }

    /**
     * @return array<array-key, float>
     */
    private function sumNetAmountsByTaxRate(string $type, OrderEntity $order, AmountCalculator $calculator): array
    {
        if (!\array_key_exists($type, $this->mappedPrices)) {
            throw DocumentException::generationError(\sprintf('Type "%s" not supported', $type));
        }

        $calculatedTaxes = $calculator->calculateTaxes(
            new PriceCollection($this->mappedPrices[$type]),
            SalesChannelDefinition::CALCULATION_TYPE_HORIZONTAL,
            $order->getTaxStatus() ?? CartPrice::TAX_STATE_NET,
            $order->getItemRounding() ?? new CashRoundingConfig(2, 0.01, true)
        );

        $netAmounts = [];
        foreach ($calculatedTaxes as $tax) {
            $netAmounts[(string) $tax->getTaxRate()] = $this->getPriceWithFallback($tax);
        }

        if ($calculatedTaxes->count() === 0) {
            foreach ($this->mappedPrices[$type] as $price) {
                $netAmounts['0'] = ($netAmounts['0'] ?? 0.0) + $this->getPriceWithFallback(null, $price);
            }
        }

        return $netAmounts;
    }
}
