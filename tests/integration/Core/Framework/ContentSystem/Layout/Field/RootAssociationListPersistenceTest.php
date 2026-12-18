<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Field;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutEntity;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\RootAssociation\RootAssociationList;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Shopware\Core\Test\Assert\WriteViolations;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeLoader;
use Shopware\Core\Test\Stub\Framework\IdsCollection;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\ConstraintViolationInterface;

/**
 * The `rootAssociations` field of `content_layout` through the real DAL: the list round-trips, a missing or
 * malformed list is a constraint violation of the field rather than a database error, and only the revision write
 * scope and the system scope may write it.
 *
 * @internal
 */
#[Package('framework')]
class RootAssociationListPersistenceTest extends TestCase
{
    use IntegrationTestBehaviour;

    private IdsCollection $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ids = new IdsCollection();
    }

    #[TestDox('stores the root associations of a created layout and reads them back in order')]
    public function testRoundTripsTheList(): void
    {
        $context = Context::createDefaultContext();

        $this->repository()->create([[...$this->layout(), 'rootAssociations' => ['manufacturer', 'manufacturer.media']]], $context);

        $layout = $this->repository()->search(new Criteria([$this->ids->get('layout')]), $context)->getEntities()->first();
        static::assertInstanceOf(ContentLayoutEntity::class, $layout);
        static::assertSame(['manufacturer', 'manufacturer.media'], $layout->getRootAssociations());
    }

    #[TestDox('rejects a created layout without root associations as a NotNull constraint violation of the field')]
    public function testRejectsAMissingListAsAConstraintViolation(): void
    {
        WriteViolations::assertRejectedAt(
            ['/0/rootAssociations' => NotNull::IS_NULL_ERROR],
            fn (): EntityWrittenContainerEvent => $this->repository()->create([$this->layout()], Context::createDefaultContext()),
        );
    }

    #[TestDox('rejects a malformed root association as a constraint violation pointing at its index')]
    public function testRejectsAMalformedPath(): void
    {
        WriteViolations::assertRejectedAt(
            ['/0/rootAssociations/1' => RootAssociationList::INVALID_ERROR],
            fn (): EntityWrittenContainerEvent => $this->repository()->create([[...$this->layout(), 'rootAssociations' => ['manufacturer', 'manufacturer..media']]], Context::createDefaultContext()),
        );
    }

    #[TestDox('refuses a write of the root associations outside the revision write scope and the system scope, and accepts it inside the revision write scope')]
    public function testRefusesAWriteOutsideTheAllowedScopes(): void
    {
        $context = Context::createDefaultContext();
        $this->repository()->create([[...$this->layout(), 'rootAssociations' => []]], $context);
        $update = [['id' => $this->ids->get('layout'), 'rootAssociations' => ['manufacturer']]];

        // The DAL raises a write-protection violation without a code, so the refusal is pinned by its pointer and
        // by the message that names the scope it saw and the scopes it requires.
        try {
            $context->scope(Context::USER_SCOPE, fn (Context $userScope): EntityWrittenContainerEvent => $this->repository()->update($update, $userScope));
            static::fail('Expected the write in the user scope to be rejected.');
        } catch (WriteException $exception) {
            $violations = array_map(
                static fn (\Throwable $inner): array => $inner instanceof WriteConstraintViolationException
                    ? array_map(static fn (ConstraintViolationInterface $violation): array => [$inner->getPath() . $violation->getPropertyPath(), $violation->getCode(), (string) $violation->getMessage()], iterator_to_array($inner->getViolations()))
                    : [],
                $exception->getExceptions(),
            );
            static::assertSame(
                [[['/0/rootAssociations', null, \sprintf('This field is write-protected. (Got: "%s" scope and "%s or %s" is required)', Context::USER_SCOPE, LayoutRevisionService::WRITE_SCOPE, Context::SYSTEM_SCOPE)]]],
                $violations,
            );
        }

        static::assertSame([], $this->reload()->getRootAssociations());

        WriteViolations::assertAccepted(
            fn (): mixed => $context->scope(LayoutRevisionService::WRITE_SCOPE, fn (Context $writeScope): EntityWrittenContainerEvent => $this->repository()->update($update, $writeScope)),
        );

        static::assertSame(['manufacturer'], $this->reload()->getRootAssociations());
    }

    private function reload(): ContentLayoutEntity
    {
        $layout = $this->repository()->search(new Criteria([$this->ids->get('layout')]), Context::createDefaultContext())->getEntities()->first();
        static::assertInstanceOf(ContentLayoutEntity::class, $layout);

        return $layout;
    }

    /**
     * @return array<string, mixed>
     */
    private function layout(): array
    {
        return [
            'id' => $this->ids->get('layout'),
            'name' => 'root-association-persistence',
            'version' => '1.0.0',
            'rootSource' => 'product',
            'layout' => [['id' => $this->ids->get('element'), 'component' => TestElementTypeLoader::RESOLVABLE, 'properties' => []]],
        ];
    }

    /**
     * @return EntityRepository<ContentLayoutCollection>
     */
    private function repository(): EntityRepository
    {
        $repository = static::getContainer()->get('content_layout.repository');
        static::assertInstanceOf(EntityRepository::class, $repository);

        return $repository;
    }
}
