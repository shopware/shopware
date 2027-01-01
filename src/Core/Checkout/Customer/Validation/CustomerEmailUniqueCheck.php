<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Customer\Validation;

use Shopware\Core\Framework\Log\Package;

/**
 * @codeCoverageIgnore Simple struct with public readonly properties.
 */
#[Package('checkout')]
final readonly class CustomerEmailUniqueCheck
{
    public function __construct(
        public string $email,
        public ?string $customerId = null,
        public ?string $boundSalesChannelId = null,
        public bool $guest = false,
    ) {
    }
}
