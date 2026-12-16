<?php declare(strict_types=1);

namespace Shopware\Core\Content\Flow\Dispatching\Storer;

use Shopware\Core\Content\Flow\Dispatching\StorableFlow;
use Shopware\Core\Content\Flow\Events\BeforeLoadStorableFlowDataEvent;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Event\FlowEventAware;
use Shopware\Core\Framework\Event\UserAware;
use Shopware\Core\Framework\Feature;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryCollection;
use Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryDefinition;
use Shopware\Core\System\User\Aggregate\UserRecovery\UserRecoveryEntity;
use Shopware\Core\System\User\Recovery\UserRecoveryRequestEvent;
use Shopware\Core\System\User\Recovery\UserRecoveryStorage;
use Shopware\Core\System\User\Recovery\UserRecoveryStruct;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[Package('after-sales')]
class UserStorer extends FlowStorer
{
    /**
     * @internal
     *
     * @param EntityRepository<UserRecoveryCollection>|null $userRecoveryRepository
     */
    public function __construct(
        /**
         * @deprecated tag:v6.8.0 - Parameter $userRecoveryRepository will be removed
         */
        private readonly ?EntityRepository $userRecoveryRepository,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly UserRecoveryStorage $userRecoveryStorage,
    ) {
    }

    public function store(FlowEventAware $event, array $stored): array
    {
        if (!$event instanceof UserAware || isset($stored[UserAware::USER_RECOVERY_ID])) {
            return $stored;
        }

        $stored[UserAware::USER_RECOVERY_ID] = $event instanceof UserRecoveryRequestEvent
            ? $event->getRecoveryId()
            : $event->getUserId();

        return $stored;
    }

    public function restore(StorableFlow $storable): void
    {
        if (!$storable->hasStore(UserAware::USER_RECOVERY_ID)) {
            return;
        }

        $storable->lazy(
            UserAware::USER_RECOVERY,
            $this->lazyLoad(...)
        );
    }

    private function lazyLoad(StorableFlow $storableFlow): UserRecoveryEntity|UserRecoveryStruct|null
    {
        $id = $storableFlow->getStore(UserAware::USER_RECOVERY_ID);
        if ($id === null) {
            return null;
        }

        if (Feature::isActive('v6.8.0.0')) {
            return $this->userRecoveryStorage->findRecoveryById($id);
        }

        \assert($this->userRecoveryRepository !== null);

        $criteria = new Criteria([$id]);
        $criteria->addAssociation('user');

        $event = new BeforeLoadStorableFlowDataEvent(
            UserRecoveryDefinition::ENTITY_NAME,
            $criteria,
            $storableFlow->getContext(),
        );

        $this->dispatcher->dispatch($event, $event->getName());

        return $this->userRecoveryRepository->search($criteria, $storableFlow->getContext())->getEntities()->get($id);
    }
}
