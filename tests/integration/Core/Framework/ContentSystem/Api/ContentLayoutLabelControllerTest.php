<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\ContentSystem\Api;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Api\Exception\MissingPrivilegeException;
use Shopware\Core\Framework\ContentSystem\ContentSystemException;
use Shopware\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewQuery;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\AdminFunctionalTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Tests\Integration\Core\Framework\ContentSystem\Layout\Overview\LayoutOverviewFixtures;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('framework')]
class ContentLayoutLabelControllerTest extends TestCase
{
    use AdminFunctionalTestBehaviour;
    use LayoutOverviewApiTestBehaviour;

    private const URL = '/api/_action/content-system/layout/label';

    private LayoutOverviewFixtures $fixtures;

    protected function setUp(): void
    {
        $this->fixtures = new LayoutOverviewFixtures(static::getContainer());
    }

    #[TestDox('answers an empty list for a shop without labels')]
    public function testShopWithoutLabelsHasNoLabels(): void
    {
        static::assertSame(['labels' => []], $this->requestJson('GET'));
    }

    #[TestDox('creates, lists, changes and deletes a label')]
    public function testLabelLifecycle(): void
    {
        $label = $this->requestJson('POST', payload: ['name' => ' Legal ', 'color' => 'grey']);

        static::assertTrue(Uuid::isValid($label['id']));
        static::assertSame(['id' => $label['id'], 'name' => 'Legal', 'color' => 'grey'], $label);
        static::assertSame(['labels' => [[...$label, 'itemCount' => 0]]], $this->requestJson('GET'));

        $updated = $this->requestJson('PATCH', '/' . $label['id'], ['name' => 'Law', 'color' => 'purple']);

        static::assertSame(['id' => $label['id'], 'name' => 'Law', 'color' => 'purple'], $updated);

        $this->getBrowser()->jsonRequest('DELETE', self::URL . '/' . $label['id']);

        static::assertSame(Response::HTTP_NO_CONTENT, $this->getBrowser()->getResponse()->getStatusCode());
        static::assertSame(['labels' => []], $this->requestJson('GET'));
    }

    #[Group('spec:ES-MANAGE-017')]
    #[TestDox('creates a label while adding it to a layout, and a different user can then add this label to another layout')]
    public function testADifferentUserCanAddALabelThatWasCreatedWhileAdding(): void
    {
        $summerSaleId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $imprintId = $this->fixtures->createLayout('Imprint', 'landing_page');
        $legal = $this->requestJson('POST', payload: ['name' => 'Legal', 'color' => 'grey']);
        $this->requestJson('POST', '/assign', ['labelId' => $legal['id'], 'layoutIds' => [$summerSaleId]]);

        $result = $this->requestJson('POST', '/assign', ['label' => ['name' => 'Summer', 'color' => 'yellow'], 'layoutIds' => [$summerSaleId]]);

        static::assertTrue($result['created']);
        static::assertSame(['name' => 'Summer', 'color' => 'yellow'], array_diff_key($result['label'], ['id' => true]));
        static::assertSame(['Legal' => [$summerSaleId], 'Summer' => [$summerSaleId]], $this->getLayoutIdsByLabelName());

        $this->actAs(['content_layout:read', 'content_layout:update']);
        static::assertSame(['Legal', 'Summer'], array_column($this->requestJson('GET')['labels'], 'name'));
        $this->requestJson('POST', '/assign', ['labelId' => $result['label']['id'], 'layoutIds' => [$imprintId]]);

        $summerLayoutIds = [$summerSaleId, $imprintId];
        sort($summerLayoutIds);
        static::assertSame(['Legal' => [$summerSaleId], 'Summer' => $summerLayoutIds], $this->getLayoutIdsByLabelName());
        static::assertSame(
            [['name' => 'Legal', 'itemCount' => 1], ['name' => 'Summer', 'itemCount' => 2]],
            array_map(static fn (array $label): array => array_diff_key($label, ['id' => true, 'color' => true]), $this->requestJson('GET')['labels']),
        );
    }

    #[TestDox('tells how many layouts got a label and how many did not, and which, when a different user deleted one of them')]
    public function testAssignAnswersHowManyLayoutsGotTheLabel(): void
    {
        $colourFamilyId = $this->fixtures->createLayout('Colour family', 'landing_page');
        $communityId = Uuid::randomHex();
        $legal = $this->requestJson('POST', payload: ['name' => 'Legal', 'color' => 'grey']);

        $result = $this->requestJson('POST', '/assign', ['labelId' => $legal['id'], 'layoutIds' => [$colourFamilyId, $communityId]]);

        static::assertSame(['label' => $legal, 'created' => false, 'assigned' => 1, 'notAssigned' => 1, 'notAssignedLayoutIds' => [$communityId]], $result);
        static::assertSame(['Legal' => [$colourFamilyId]], $this->getLayoutIdsByLabelName());
    }

    #[TestDox('removes a label from a layout')]
    public function testUnassignRemovesTheLabelFromALayout(): void
    {
        $layoutId = $this->fixtures->createLayout('Summer sale', 'landing_page');
        $legal = $this->requestJson('POST', '/assign', ['label' => ['name' => 'Legal', 'color' => 'grey'], 'layoutIds' => [$layoutId]])['label'];

        $result = $this->requestJson('POST', '/unassign', ['labelId' => $legal['id'], 'layoutIds' => [$layoutId]]);

        static::assertSame(['unassigned' => 1, 'notUnassigned' => 0, 'notUnassignedLayoutIds' => []], $result);
        static::assertSame(['Legal' => []], $this->getLayoutIdsByLabelName());
    }

    #[TestDox('serves bodies that validate against the schemas the routes declare')]
    public function testResponsesMatchTheirSchemas(): void
    {
        $layoutId = $this->fixtures->createLayout('Summer sale', 'landing_page');

        $this->requestJson('POST', payload: ['name' => 'Legal', 'color' => 'grey']);
        $this->assertResponseMatchesSchema('content-system-layout-label.json', '/_action/content-system/layout/label', 'post');

        $label = $this->requestJson('POST', '/assign', ['label' => ['name' => 'Summer', 'color' => 'yellow'], 'layoutIds' => [$layoutId, Uuid::randomHex()]])['label'];
        $this->assertResponseMatchesSchema('content-system-layout-label.json', '/_action/content-system/layout/label/assign', 'post');

        $this->requestJson('GET');
        $this->assertResponseMatchesSchema('content-system-layout-label.json', '/_action/content-system/layout/label', 'get');

        $this->requestJson('PATCH', '/' . $label['id'], ['name' => 'Summer 2027', 'color' => 'amber']);
        $this->assertResponseMatchesSchema('content-system-layout-label.json', '/_action/content-system/layout/label/{labelId}', 'patch');

        $this->requestJson('POST', '/unassign', ['labelId' => $label['id'], 'layoutIds' => [$layoutId, Uuid::randomHex()]]);
        $this->assertResponseMatchesSchema('content-system-layout-label.json', '/_action/content-system/layout/label/unassign', 'post');
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('invalidRequestProvider')]
    #[TestDox('rejects $_dataName and changes nothing')]
    public function testInvalidRequestIsABadRequest(string $method, string $path, array $payload): void
    {
        $this->getBrowser()->jsonRequest($method, self::URL . $path, $payload);

        $this->getError(Response::HTTP_BAD_REQUEST);
        static::assertSame(0, $this->countRows('content_layout_label'));
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>}>
     */
    public static function invalidRequestProvider(): iterable
    {
        $layoutId = Uuid::randomHex();
        $labelId = Uuid::randomHex();
        $tooManyLayoutIds = array_map(static fn (): string => Uuid::randomHex(), range(0, LayoutOverviewQuery::MAX_IDS_PER_LIST));

        yield 'a new label without a name' => ['POST', '', ['color' => 'grey']];
        yield 'a new label whose name is only spaces' => ['POST', '', ['name' => '  ', 'color' => 'grey']];
        yield 'a new label whose name is longer than 255 characters' => ['POST', '', ['name' => str_repeat('a', 256), 'color' => 'grey']];
        yield 'a new label without a colour' => ['POST', '', ['name' => 'Legal']];
        yield 'a new label with a colour that is not in the palette' => ['POST', '', ['name' => 'Legal', 'color' => '#ff0000']];
        yield 'a change without a colour' => ['PATCH', '/' . $labelId, ['name' => 'Legal']];
        yield 'a change with a blank name' => ['PATCH', '/' . $labelId, ['name' => ' ', 'color' => 'grey']];
        yield 'an assignment without a label' => ['POST', '/assign', ['layoutIds' => [$layoutId]]];
        yield 'an assignment with a label id and a new label' => ['POST', '/assign', ['labelId' => $labelId, 'label' => ['name' => 'Legal', 'color' => 'grey'], 'layoutIds' => [$layoutId]]];
        yield 'an assignment with a new label whose colour is not in the palette' => ['POST', '/assign', ['label' => ['name' => 'Legal', 'color' => 'blue'], 'layoutIds' => [$layoutId]]];
        yield 'an assignment with a new label whose name is blank' => ['POST', '/assign', ['label' => ['name' => '', 'color' => 'grey'], 'layoutIds' => [$layoutId]]];
        yield 'an assignment without layouts' => ['POST', '/assign', ['labelId' => $labelId]];
        yield 'an assignment with an empty list of layouts' => ['POST', '/assign', ['labelId' => $labelId, 'layoutIds' => []]];
        yield 'an assignment with a layout id that is no id' => ['POST', '/assign', ['labelId' => $labelId, 'layoutIds' => ['summer-sale']]];
        yield 'an assignment with a label id that is no id' => ['POST', '/assign', ['labelId' => 'legal', 'layoutIds' => [$layoutId]]];
        yield 'a removal without a label' => ['POST', '/unassign', ['layoutIds' => [$layoutId]]];
        yield 'a removal with an empty list of layouts' => ['POST', '/unassign', ['labelId' => $labelId, 'layoutIds' => []]];
        yield 'an assignment to more layouts than a list has' => ['POST', '/assign', ['label' => ['name' => 'Legal', 'color' => 'grey'], 'layoutIds' => $tooManyLayoutIds]];
        yield 'a removal from more layouts than a list has' => ['POST', '/unassign', ['labelId' => $labelId, 'layoutIds' => $tooManyLayoutIds]];
    }

    #[TestDox('rejects a field the route does not declare')]
    public function testUnknownFieldIsABadRequest(): void
    {
        $this->getBrowser()->jsonRequest('POST', self::URL, ['name' => 'Legal', 'color' => 'grey', 'layoutIds' => []]);

        static::assertSame(ContentSystemException::UNKNOWN_REQUEST_FIELD, $this->getError(Response::HTTP_BAD_REQUEST)['code']);
        static::assertSame(0, $this->countRows('content_layout_label'));
    }

    #[TestDox('answers a conflict for a second label with the name of another')]
    public function testNameOfAnotherLabelIsAConflict(): void
    {
        $this->requestJson('POST', payload: ['name' => 'Legal', 'color' => 'grey']);

        $this->getBrowser()->jsonRequest('POST', self::URL, ['name' => ' Legal ', 'color' => 'red']);

        static::assertSame(ContentSystemException::LAYOUT_LABEL_NAME_NOT_UNIQUE, $this->getError(Response::HTTP_CONFLICT)['code']);
        static::assertSame(1, $this->countRows('content_layout_label'));
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('unknownLabelRequestProvider')]
    #[TestDox('answers not found for $_dataName')]
    public function testUnknownLabelIsNotFound(string $method, string $path, array $payload): void
    {
        $this->getBrowser()->jsonRequest($method, self::URL . $path, $payload);

        static::assertSame(ContentSystemException::LAYOUT_LABEL_NOT_FOUND, $this->getError(Response::HTTP_NOT_FOUND)['code']);
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>}>
     */
    public static function unknownLabelRequestProvider(): iterable
    {
        $labelId = Uuid::randomHex();

        yield 'the change of a label that does not exist' => ['PATCH', '/' . $labelId, ['name' => 'Legal', 'color' => 'grey']];
        yield 'the delete of a label that does not exist' => ['DELETE', '/' . $labelId, []];
        yield 'the assignment of a label that does not exist' => ['POST', '/assign', ['labelId' => $labelId, 'layoutIds' => [Uuid::randomHex()]]];
        yield 'the removal of a label that does not exist' => ['POST', '/unassign', ['labelId' => $labelId, 'layoutIds' => [Uuid::randomHex()]]];
    }

    #[TestDox('requires the privilege to read a layout for the list')]
    public function testListRequiresTheReadPrivilege(): void
    {
        $this->actAs([]);

        $this->getBrowser()->jsonRequest('GET', self::URL);

        $this->assertMissingPrivilege('content_layout:read');
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('changeRequestProvider')]
    #[TestDox('requires the privilege to update a layout for $_dataName')]
    public function testChangeRequiresTheUpdatePrivilege(string $method, string $path, array $payload): void
    {
        $this->actAs(['content_layout:read']);

        $this->getBrowser()->jsonRequest($method, self::URL . $path, $payload);

        $this->assertMissingPrivilege('content_layout:update');
        static::assertSame(0, $this->countRows('content_layout_label'));
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>}>
     */
    public static function changeRequestProvider(): iterable
    {
        $labelId = Uuid::randomHex();

        yield 'the create of a label' => ['POST', '', ['name' => 'Legal', 'color' => 'grey']];
        yield 'the change of a label' => ['PATCH', '/' . $labelId, ['name' => 'Legal', 'color' => 'grey']];
        yield 'the delete of a label' => ['DELETE', '/' . $labelId, []];
        yield 'the assignment of a label' => ['POST', '/assign', ['label' => ['name' => 'Legal', 'color' => 'grey'], 'layoutIds' => [Uuid::randomHex()]]];
        yield 'the removal of a label' => ['POST', '/unassign', ['labelId' => $labelId, 'layoutIds' => [Uuid::randomHex()]]];
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function requestJson(string $method, string $path = '', array $payload = []): array
    {
        $this->getBrowser()->jsonRequest($method, self::URL . $path, $payload);
        $response = $this->getBrowser()->getResponse();

        static::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, list<string>> the ids of the layouts of each label in ascending order, by the name of the
     *                                     label
     */
    private function getLayoutIdsByLabelName(): array
    {
        $rows = static::getContainer()->get(Connection::class)->fetchAllAssociative(
            'SELECT `label`.`name`, LOWER(HEX(`mapping`.`content_layout_id`)) AS `layout_id`
             FROM `content_layout_label` `label`
             LEFT JOIN `content_layout_label_mapping` `mapping` ON `mapping`.`content_layout_label_id` = `label`.`id`
             ORDER BY `label`.`name`, `mapping`.`content_layout_id`'
        );

        $layoutIds = [];
        foreach ($rows as $row) {
            $layoutIds[(string) $row['name']] ??= [];

            if ($row['layout_id'] !== null) {
                $layoutIds[(string) $row['name']][] = (string) $row['layout_id'];
            }
        }

        return $layoutIds;
    }

    private function assertMissingPrivilege(string $privilege): void
    {
        $error = $this->getError(Response::HTTP_FORBIDDEN);

        static::assertSame(MissingPrivilegeException::MISSING_PRIVILEGE_ERROR, $error['code']);
        static::assertSame([$privilege], json_decode($error['detail'], true, 512, \JSON_THROW_ON_ERROR)['missingPrivileges']);
    }

    private function countRows(string $table): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM `' . $table . '`');
    }
}
