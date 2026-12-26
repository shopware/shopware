<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Promotion\Cart\Error;

use Shopware\Core\Checkout\Cart\Error\Error;
use Shopware\Core\Framework\Deprecation\BCChange\ParameterTypeNarrowing;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;

#[Package('checkout')]
class PromotionNotEligibleError extends Error
{
    private const KEY = 'promotion-not-eligible';

    /**
     * @param list<string> $ruleIds Condition rule entity IDs to enable rule-specific snippet lookup
     * @param bool $persistent Whether the error survives cart recalculation (true for once-raised
     *                         collector errors, false for calculator errors re-evaluated each pass)
     */
    #[ParameterTypeNarrowing(version: 'v6.8.0', parameterName: 'promotionId', newType: 'string', description: 'The parameter becomes required and non-nullable and moves to position two, before $reason, so all other parameters can remain optional.')]
    public function __construct(
        protected string $name,
        private readonly ?string $reason = null,
        private readonly array $ruleIds = [],
        private readonly bool $persistent = false,
        private readonly ?string $promotionId = null
    ) {
        if ($promotionId === null) {
            Feature::triggerDeprecationOrThrow(
                'v6.8.0.0',
                'Passing null for $promotionId is deprecated and will not be allowed in v6.8.0.0. Please provide a valid string value for this parameter.'
            );
        }

        $this->message = \sprintf('Promotion %s not eligible for cart!', $this->name);

        parent::__construct($this->message);
    }

    public function isPersistent(): bool
    {
        return $this->persistent;
    }

    public function getId(): string
    {
        // @deprecated tag:v6.8.0 - Remove the null check for $promotionId and directly concatenate it to the key.
        return self::KEY . ($this->promotionId !== null ? '-' . $this->promotionId : '');
    }

    public function getLevel(): int
    {
        return self::LEVEL_NOTICE;
    }

    public function getMessageKey(): string
    {
        return $this->reason !== null ? self::KEY . '-' . $this->reason : self::KEY;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function blockOrder(): bool
    {
        return false;
    }

    public function getParameters(): array
    {
        return [
            'name' => $this->name,
        ];
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    /**
     * @return list<string>
     */
    public function getRuleIds(): array
    {
        return $this->ruleIds;
    }

    public function getPromotionId(): ?string
    {
        return $this->promotionId;
    }
}
