<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Validation\Email;

use Shopware\Core\Framework\Log\Package;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * @internal
 */
#[Package('framework')]
final class EmailConstraints
{
    /**
     * @return list<Constraint>
     */
    public static function required(?string $invalidEmailMessage = null): array
    {
        return [new NotBlank(), new Email(message: $invalidEmailMessage)];
    }
}
