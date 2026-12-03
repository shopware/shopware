<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Element\StoredElement;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutCollection;
use Shopware\Core\Framework\ContentSystem\Layout\Entity\ContentLayoutEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Test\Stub\ContentSystem\TestElementTypeLoader;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
class ContentLayoutWriteControllerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;

    private const BASE_URL = '/api/_action/content-system/layout/';

    #[TestDox('a write names the live revision it replaces and answers the new one, which the next write names')]
    public function testWriteRoundTrip(): void
    {
        $layoutId = $this->createLayout();
        $live = $this->json('GET', $layoutId . '/live-revision')['liveRevisionId'];

        $first = $this->json('POST', 'write', ['rows' => [$this->row($layoutId, $live, ['first'])]])['liveRevisionIds'][$layoutId];
        static::assertSame(['first'], $this->liveIds($layoutId));
        static::assertSame($first, $this->json('GET', $layoutId . '/live-revision')['liveRevisionId']);

        $this->json('POST', 'write', ['rows' => [$this->row($layoutId, $first, ['second'])]]);
        static::assertSame(['second'], $this->liveIds($layoutId));
    }

    #[TestDox('a write naming a stale live revision is a conflict and writes nothing')]
    public function testWriteWithAStaleLiveRevisionConflicts(): void
    {
        $layoutId = $this->createLayout();
        $stale = $this->json('GET', $layoutId . '/live-revision')['liveRevisionId'];
        $this->json('POST', 'write', ['rows' => [$this->row($layoutId, $stale, ['first'])]]);

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'write', ['rows' => [$this->row($layoutId, $stale, ['second'])]]);

        static::assertSame([ContentSystemException::LAYOUT_VERSION_CONFLICT], $this->errorCodes(Response::HTTP_CONFLICT));
        static::assertSame(['first'], $this->liveIds($layoutId));
    }

    #[TestDox('a write without a live revision creates the layout from its fields')]
    public function testWriteCreatesALayout(): void
    {
        $layoutId = Uuid::randomHex();

        $written = $this->json('POST', 'write', ['rows' => [[
            ...$this->row($layoutId, null, ['created']),
            'fields' => ['name' => 'created', 'version' => '1.0.0', 'rootSource' => 'category'],
        ]]])['liveRevisionIds'];

        static::assertSame(['created'], $this->liveIds($layoutId));
        static::assertSame($written[$layoutId], $this->json('GET', $layoutId . '/live-revision')['liveRevisionId']);
    }

    #[TestDox('a tree the codec rejects is a write rejection pointing at the row\'s layout')]
    public function testUndecodableTreeIsAWriteRejection(): void
    {
        $layoutId = $this->createLayout();
        $live = $this->json('GET', $layoutId . '/live-revision')['liveRevisionId'];

        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'write', ['rows' => [[
            'id' => $layoutId,
            'expectedHeadRevisionId' => $live,
            'layout' => ['not-an-element'],
        ]]]);

        $error = $this->errors(Response::HTTP_BAD_REQUEST)[0];
        static::assertSame(ContentSystemException::INVALID_FIELD_VALUE_TYPE, $error['code']);
        static::assertSame('/0/layout', $error['source']['pointer']);
    }

    /**
     * @param array<string, mixed> $row
     */
    #[DataProvider('invalidRows')]
    #[TestDox('$_dataName is a bad request')]
    public function testInvalidRowIsABadRequest(array $row): void
    {
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'write', ['rows' => [$row]]);

        $this->errors(Response::HTTP_BAD_REQUEST);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidRows(): iterable
    {
        $valid = ['id' => str_repeat('a', 32), 'expectedHeadRevisionId' => str_repeat('b', 32), 'layout' => []];

        yield 'an upper-case layout id' => [[...$valid, 'id' => str_repeat('A', 32)]];
        yield 'an upper-case live revision id' => [[...$valid, 'expectedHeadRevisionId' => str_repeat('B', 32)]];
        yield 'a row without its live revision id' => [array_diff_key($valid, ['expectedHeadRevisionId' => true])];
        yield 'a row with an unknown field' => [[...$valid, 'expectedVersion' => 'x']];
    }

    #[TestDox('writing requires the update privilege and reading the live revision the read privilege')]
    public function testRoutesRequireTheirPrivilege(): void
    {
        $layoutId = $this->createLayout();
        $live = $this->json('GET', $layoutId . '/live-revision')['liveRevisionId'];

        $this->actAs(['content_layout:read']);
        static::assertSame($live, $this->json('GET', $layoutId . '/live-revision')['liveRevisionId']);
        $this->getBrowser()->jsonRequest('POST', self::BASE_URL . 'write', ['rows' => [$this->row($layoutId, $live, ['first'])]]);
        $this->assertMissingPrivilege('content_layout:update');
        static::assertSame(['live'], $this->liveIds($layoutId));

        $this->actAs([]);
        $this->getBrowser()->jsonRequest('GET', self::BASE_URL . $layoutId . '/live-revision');
        $this->assertMissingPrivilege('content_layout:read');
    }

    /**
     * @param list<string> $elementIds
     *
     * @return array{id: string, expectedHeadRevisionId: string|null, layout: list<array<string, mixed>>}
     */
    private function row(string $layoutId, ?string $expectedHeadRevisionId, array $elementIds): array
    {
        return [
            'id' => $layoutId,
            'expectedHeadRevisionId' => $expectedHeadRevisionId,
            'layout' => array_map(static fn (string $id): array => ['id' => $id, 'component' => TestElementTypeLoader::RESOLVABLE, 'properties' => []], $elementIds),
        ];
    }

    /**
     * @return list<string>
     */
    private function errorCodes(int $status): array
    {
        return array_column($this->errors($status), 'code');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function errors(int $status): array
    {
        $response = $this->getBrowser()->getResponse();
        static::assertSame($status, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR)['errors'];
    }

    /**
     * @param list<string> $privileges
     */
    private function actAs(array $privileges): void
    {
        $this->resetBrowser();
        $this->getBrowser(true, [], $privileges);
    }

    private function assertMissingPrivilege(string $privilege): void
    {
        $error = $this->errors(Response::HTTP_FORBIDDEN)[0];
        static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, $error['code']);

        $detail = json_decode($error['detail'], true, 512, \JSON_THROW_ON_ERROR);
        static::assertSame([$privilege], $detail['missingPrivileges']);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function json(string $method, string $path, array $payload = []): array
    {
        $this->getBrowser()->jsonRequest($method, self::BASE_URL . $path, $payload);
        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    private function createLayout(): string
    {
        $id = Uuid::randomHex();

        $this->repository()->create([[
            'id' => $id,
            'name' => 'write-' . $id,
            'version' => '1.0.0',
            'rootSource' => 'category',
            'layout' => [['id' => 'live', 'component' => TestElementTypeLoader::RESOLVABLE, 'properties' => []]],
        ]], Context::createDefaultContext());

        return $id;
    }

    /**
     * @return list<string>
     */
    private function liveIds(string $layoutId): array
    {
        $layout = $this->repository()->search(new Criteria([$layoutId]), Context::createDefaultContext())->getEntities()->first();
        static::assertInstanceOf(ContentLayoutEntity::class, $layout);

        return array_map(static fn (StoredElement $element): string => $element->id, $layout->getLayout());
    }

    /**
     * @return EntityRepository<ContentLayoutCollection>
     */
    private function repository(): EntityRepository
    {
        return static::getContainer()->get('content_layout.repository');
    }
}
