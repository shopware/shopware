<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Revision;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\ContentSystem\Layout\Codec\StoredTreeCodec;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Revision\LayoutRevisionService;
use Shopware\Core\Framework\ContentSystem\Layout\StoredTree;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeLoader;

/**
 * A draft revision is admitted by `LayoutRevisionService`, a layout write by the DAL, which runs the same passes
 * spread over its own phases: the write boundary in the field serializer, the constraint descriptor in field
 * validation, the gate on `PreWriteValidationEvent`. This test feeds one tree to both and compares the
 * violations by code, pointer and message, so a draft can't admit what a layout write rejects or report it differently.
 *
 * @internal
 */
#[Package('framework')]
class LayoutAdmissionParityTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private Context $context;

    protected function setUp(): void
    {
        $this->context = Context::createDefaultContext();
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>, int}>
     */
    public static function wellFormednessCaseProvider(): iterable
    {
        yield 'a well-formed tree, admitted by both' => [[self::element('a')], 0];

        yield 'a repeated element id, rejected by the write boundary' => [[self::element('twin'), self::element('twin')], 1];

        yield 'an unregistered component, rejected by the gate' => [[
            ['id' => 'a', 'component' => 'Sw:Test:DoesNotExist', 'properties' => []],
        ], 1];

        yield 'an unknown style option, rejected by the constraint descriptor before the gate' => [[
            [...self::element('a'), 'style' => ['no-such-option' => 'x']],
        ], 1];

        yield 'a property of the wrong type, rejected by the constraint descriptor before the gate' => [[
            ['id' => 'a', 'component' => TestElementTypeLoader::DEFAULTED_PRIMITIVE, 'properties' => ['headline' => ['nested' => true]]],
        ], 1];

        yield 'two unknown style options, rejected by the constraint descriptor in tree order' => [[
            [...self::element('b'), 'style' => ['no-such-option' => 'x']],
            [...self::element('a'), 'style' => ['another-unknown-option' => 'y']],
        ], 2];

        yield 'two unregistered components, rejected by the gate in tree order' => [[
            ['id' => 'b', 'component' => 'Sw:Test:DoesNotExist', 'properties' => []],
            ['id' => 'a', 'component' => 'Sw:Test:AlsoMissing', 'properties' => []],
        ], 2];
    }

    /**
     * @param list<array<string, mixed>> $tree
     */
    #[DataProvider('wellFormednessCaseProvider')]
    #[TestDox('rejects a tree in a draft revision for the same reasons, in the same order, as in a layout write: $_dataName')]
    public function testDraftAndLayoutWriteRejectTheSameTreeAlike(array $tree, int $reasons): void
    {
        $layoutId = $this->createLayout();
        $draftRejection = $this->draftRejection($layoutId, $tree);

        static::assertSame($this->layoutWriteRejection($layoutId, $tree), $draftRejection);
        static::assertCount($reasons, $draftRejection);
    }

    #[TestDox('admits an unresolvable tree in a draft revision that a layout write rejects, since only publishing enforces resolvability')]
    public function testOnlyTheLayoutWriteEnforcesResolvability(): void
    {
        $layoutId = $this->createLayout();
        $tree = [['id' => 'a', 'component' => TestElementTypeLoader::UNRESOLVABLE, 'properties' => []]];

        static::assertSame([], $this->draftRejection($layoutId, $tree));
        static::assertNotSame([], $this->layoutWriteRejection($layoutId, $tree));
    }

    /**
     * @return array{id: string, component: string, properties: array<string, mixed>}
     */
    private static function element(string $id): array
    {
        return ['id' => $id, 'component' => TestElementTypeLoader::RESOLVABLE, 'properties' => []];
    }

    /**
     * @param list<array<string, mixed>> $tree
     *
     * @return list<array{code: ?string, pointer: string, message: string}>
     */
    private function layoutWriteRejection(string $layoutId, array $tree): array
    {
        try {
            $this->repository()->update([['id' => $layoutId, 'layout' => $tree]], $this->context);
        } catch (WriteException $exception) {
            $violations = [];

            foreach ($exception->getExceptions() as $inner) {
                static::assertInstanceOf(WriteConstraintViolationException::class, $inner);
                $violations = [...$violations, ...$this->violations($inner)];
            }

            return $violations;
        }

        return [];
    }

    /**
     * @param list<array<string, mixed>> $tree
     *
     * @return list<array{code: ?string, pointer: string, message: string}>
     */
    private function draftRejection(string $layoutId, array $tree): array
    {
        $service = static::getContainer()->get(LayoutRevisionService::class);
        $draft = $service->createDraft($layoutId, $this->context);
        $decoded = new StoredTree(static::getContainer()->get(StoredTreeCodec::class)->decode($tree), null, []);

        try {
            $service->appendRevision($layoutId, $draft->id, $draft->head, static fn (): StoredTree => $decoded, $this->context);
        } catch (WriteConstraintViolationException $exception) {
            return $this->violations($exception);
        }

        return [];
    }

    /**
     * @return list<array{code: ?string, pointer: string, message: string}>
     */
    private function violations(WriteConstraintViolationException $exception): array
    {
        $violations = [];

        foreach ($exception->getViolations() as $violation) {
            $violations[] = ['code' => $violation->getCode(), 'pointer' => $exception->getPath() . $violation->getPropertyPath(), 'message' => (string) $violation->getMessage()];
        }

        return $violations;
    }

    private function createLayout(): string
    {
        $id = Uuid::randomHex();

        $this->repository()->create([[
            'id' => $id,
            'name' => 'admission-parity-' . $id,
            'version' => '1.0.0',
            'rootSource' => 'category',
            'rootAssociations' => [],
            'layout' => [self::element('live')],
        ]], $this->context);

        return $id;
    }

    /**
     * @return EntityRepository<ContentLayoutCollection>
     */
    private function repository(): EntityRepository
    {
        return static::getContainer()->get('content_layout.repository');
    }
}
