<?php declare(strict_types=1);

namespace Shopware\Core\Framework\DataAbstractionLayer\Write\Validation;

use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\ShopwareHttpException;
use Symfony\Component\HttpFoundation\Response;

#[Package('framework')]
class RestrictDeleteViolationException extends ShopwareHttpException
{
    /**
     * @var RestrictDeleteViolation[]
     */
    private readonly array $restrictions;

    /**
     * @param RestrictDeleteViolation[] $restrictions
     */
    public function __construct(
        EntityDefinition $definition,
        array $restrictions
    ) {
        $restriction = $restrictions[0];
        $usages = [];
        $usagesStrings = [];

        foreach ($restriction->getRestrictions() as $entityName => $rows) {
            $name = $entityName;
            $usages[] = [
                'entityName' => $name,
                'count' => \count($rows),
            ];
            $usagesStrings[] = \sprintf('%s (%d)', $name, \count($rows));
        }

        $this->restrictions = $restrictions;

        $metaData = array_merge(
            ...array_map(static fn (RestrictDeleteViolation $violation): array => $violation->getRestrictions(), $restrictions)
        );

        parent::__construct(
            'The delete request for {{ entity }} was denied due to a conflict. The entity is currently in use by: {{ usagesString }}',
            ['entity' => $definition->getEntityName(), 'usagesString' => implode(', ', $usagesStrings), 'usages' => $usages, 'metaData' => $metaData]
        );
    }

    /**
     * @return RestrictDeleteViolation[]
     */
    public function getRestrictions(): array
    {
        return $this->restrictions;
    }

    public function getStatusCode(): int
    {
        return Response::HTTP_CONFLICT;
    }

    public function getErrorCode(): string
    {
        return 'FRAMEWORK__DELETE_RESTRICTED';
    }
}
