<?php declare(strict_types=1);

namespace Shopware\Core\Checkout\Customer\Exception;

use Shopware\Core\Checkout\Customer\CustomerException;
use Shopware\Core\Framework\Deprecation\BCChange\ParameterRemoval;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;

/**
 * @codeCoverageIgnore
 */
#[Package('checkout')]
class CustomerNotFoundByHashException extends CustomerException
{
    #[ParameterRemoval(version: 'v6.8.0', parameterName: 'hash', description: 'The submitted token is a secret and is not part of the message or the parameters.')]
    public function __construct(#[\SensitiveParameter] ?string $hash = null) // @phpstan-ignore constructor.unusedParameter (deprecated parameter, removed in v6.8.0; the token must not reach the message or the parameters)
    {
        if (\func_num_args() > 0) {
            Feature::triggerDeprecationOrThrow(
                'v6.8.0.0',
                'Passing $hash to ' . self::class . '::__construct is deprecated. The token is a secret and is not part of the message or the parameters.',
            );
        }

        parent::__construct(
            Response::HTTP_NOT_FOUND,
            self::CUSTOMER_NOT_FOUND_BY_HASH,
            'No matching customer for the recovery hash was found.'
        );
    }
}
