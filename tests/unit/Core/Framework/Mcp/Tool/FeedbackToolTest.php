<?php declare(strict_types=1);

namespace Shopware\Tests\Unit\Core\Framework\Mcp\Tool;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Feedback\McpFeedbackEnvironment;
use Shopware\Core\Framework\Mcp\Feedback\McpFeedbackFormLink;
use Shopware\Core\Framework\Mcp\Feedback\McpFeedbackScrubber;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Tool\FeedbackTool;

/**
 * @internal
 */
#[Package('framework')]
#[CoversClass(FeedbackTool::class)]
class FeedbackToolTest extends TestCase
{
    private const ID = '0190a1b2c3d44e5f8a9b0c1d2e3f4a5b';

    private McpFeedbackEnvironment&Stub $environment;

    protected function setUp(): void
    {
        $this->environment = static::createStub(McpFeedbackEnvironment::class);
        $this->environment->method('unknownTools')->willReturnCallback(
            static fn (array $names): array => array_values(array_diff($names, ['shopware-entity-search', 'shopware-entity-upsert', 'acme-report-revenue'])),
        );
        $this->environment->method('shopLiterals')->willReturn(['customer-shop.example']);
        $this->environment->method('describe')->willReturn([
            'shopwareVersion' => '6.7.11.1',
            'protocolVersion' => '2025-06-18',
            'client' => ['name' => 'claude-code', 'version' => '2.1.0'],
            'toolsets' => ['entity'],
            'extensions' => [['type' => 'plugin', 'name' => 'AcmeMcpPlugin']],
        ]);
    }

    public function testReturnsAScrubbedReportAndAPrefilledFormLink(): void
    {
        $result = $this->tool()(
            category: 'error',
            goal: 'Rename the product ' . self::ID . ' of jane@example.com',
            steps: [
                ['tool' => 'shopware-entity-search', 'outcome' => 'found 1 record on https://customer-shop.example/admin'],
                ['tool' => 'shopware-entity-upsert', 'outcome' => 'error invalid_arguments'],
            ],
            errors: [[
                'code' => 'invalid_arguments',
                'message' => 'Field "name" of ' . self::ID . ' is invalid for customer-shop.example',
                'tool' => 'shopware-entity-upsert',
                'parameters' => ['productId' => self::ID, 'name' => 'Summer Sale'],
            ]],
            expected: 'The product is renamed',
            actual: 'An error from 203.0.113.42',
        );

        static::assertFalse($result->isError());
        static::assertIsArray($result->data);
        static::assertSame([
            'category' => 'error',
            'goal' => 'Rename the product [redacted] of [email]',
            'steps' => [
                ['tool' => 'shopware-entity-search', 'outcome' => 'found 1 record on [url]'],
                ['tool' => 'shopware-entity-upsert', 'outcome' => 'error invalid_arguments'],
            ],
            'errors' => [[
                'code' => 'invalid_arguments',
                'message' => 'Field "name" of [redacted] is invalid for [redacted]',
                'parameters' => ['productId', 'name'],
                'tool' => 'shopware-entity-upsert',
            ]],
            'expected' => 'The product is renamed',
            'actual' => 'An error from [ip]',
            'environment' => [
                'shopwareVersion' => '6.7.11.1',
                'protocolVersion' => '2025-06-18',
                'client' => ['name' => 'claude-code', 'version' => '2.1.0'],
                'toolsets' => ['entity'],
                'extensions' => [['type' => 'plugin', 'name' => 'AcmeMcpPlugin']],
            ],
        ], $result->data['report']);

        static::assertFalse($result->data['feedbackUrlTruncated']);
        static::assertStringStartsWith(McpFeedbackFormLink::FORM_URL . '?usp=pp_url&', $result->data['feedbackUrl']);
        static::assertStringContainsString('Nothing has been sent', (string) $result->summary);
        // The user has to know where the report goes and that opening the link already sends it there.
        static::assertStringContainsString('names of people and postal addresses cannot be detected', (string) $result->summary);
        static::assertStringContainsString('check it for names and addresses before opening the link', (string) $result->summary);
        static::assertStringContainsString('Google Form', (string) $result->summary);
        static::assertStringContainsString('opening it transfers the report to Google, before the form is submitted', (string) $result->summary);
    }

    public function testNothingIdentifyingLeavesTheShopInTheResultOrTheLink(): void
    {
        $result = $this->tool()(
            category: 'other',
            goal: 'Work on https://customer-shop.example for jane@example.com, product ' . self::ID,
            steps: [['tool' => 'shopware-entity-search', 'outcome' => 'listed customer-shop.example ' . self::ID]],
            errors: [['code' => 'tool_error', 'message' => 'Summer Sale for customer-shop.example', 'parameters' => ['name' => 'Summer Sale']]],
            expected: 'See ' . self::ID,
            actual: 'Contact +49 170 1234567',
        );

        static::assertIsArray($result->data);
        $everything = json_encode($result->data, \JSON_THROW_ON_ERROR) . rawurldecode($result->data['feedbackUrl']);

        foreach (['customer-shop.example', 'jane@example.com', self::ID, 'Summer Sale', '1234567'] as $secret) {
            static::assertStringNotContainsString($secret, $everything);
        }
    }

    public function testLinkCarriesTheFieldsOfTheReportByEntryId(): void
    {
        $result = $this->tool()(
            category: 'loop',
            goal: 'Find a product',
            steps: [['tool' => 'shopware-entity-search', 'outcome' => 'empty']],
            errors: [['code' => 'not_found', 'message' => 'Nothing there', 'parameters' => ['id' => 'x']]],
        );

        static::assertIsArray($result->data);
        $query = self::query($result->data['feedbackUrl']);

        static::assertSame(['usp', 'entry.2005681824', 'entry.46660091', 'entry.1272657738', 'entry.709509630', 'entry.386570571'], array_keys($query));
        static::assertSame('pp_url', $query['usp']);
        static::assertSame('loop', $query['entry.2005681824']);
        static::assertSame('Find a product', $query['entry.46660091']);
        static::assertSame('1. `shopware-entity-search`: empty', $query['entry.1272657738']);
        static::assertSame('- `not_found`: Nothing there Parameters: id.', $query['entry.709509630']);
        static::assertStringContainsString('- Shopware: 6.7.11.1', $query['entry.386570571']);
        static::assertStringContainsString('- Client: claude-code 2.1.0', $query['entry.386570571']);
        static::assertStringContainsString('- Extensions: plugin AcmeMcpPlugin', $query['entry.386570571']);
    }

    public function testKeepsTheCompleteReportWhenTheLinkHasToBeShortened(): void
    {
        $steps = array_fill(0, 20, ['tool' => 'shopware-entity-search', 'outcome' => str_repeat('empty result, retried with other filters ', 4)]);
        $errors = array_fill(0, 10, ['code' => 'invalid_arguments', 'message' => str_repeat('The filter is not valid for this entity. ', 8), 'parameters' => []]);

        $result = $this->tool()(category: 'loop', goal: str_repeat('Find a product. ', 40), steps: $steps, errors: $errors, expected: str_repeat('e ', 300), actual: str_repeat('a ', 300));

        static::assertIsArray($result->data);
        static::assertTrue($result->data['feedbackUrlTruncated']);
        static::assertLessThanOrEqual(McpFeedbackFormLink::MAX_URL_LENGTH, \strlen($result->data['feedbackUrl']));
        static::assertCount(20, $result->data['report']['steps']);
        static::assertCount(10, $result->data['report']['errors']);
        static::assertSame(str_repeat('empty result, retried with other filters ', 4), $result->data['report']['steps'][0]['outcome'] . ' ');
        static::assertStringContainsString('shortened report', (string) $result->summary);
    }

    public function testCapsEveryField(): void
    {
        $steps = array_fill(0, 25, ['tool' => 'shopware-entity-search', 'outcome' => 'empty']);
        $errors = array_fill(0, 12, ['code' => 'c', 'message' => 'm']);

        $result = $this->tool()(
            category: 'other',
            goal: str_repeat('goal ', 200),
            steps: $steps,
            errors: $errors,
            expected: str_repeat('expected ', 200),
            actual: str_repeat('actual ', 200),
        );

        static::assertIsArray($result->data);
        $report = $result->data['report'];
        static::assertSame(FeedbackTool::MAX_GOAL_LENGTH, mb_strlen($report['goal']));
        static::assertSame(FeedbackTool::MAX_EXPECTED_LENGTH, mb_strlen($report['expected']));
        static::assertSame(FeedbackTool::MAX_ACTUAL_LENGTH, mb_strlen($report['actual']));
        static::assertCount(FeedbackTool::MAX_STEPS, $report['steps']);
        static::assertCount(FeedbackTool::MAX_ERRORS, $report['errors']);
    }

    public function testAcceptsAnyErrorCodeAndScrubsIt(): void
    {
        $result = $this->tool()(
            category: 'error',
            goal: 'g',
            errors: [
                ['code' => 'unprocessable_entity', 'message' => 'm'],
                ['code' => 'code-' . self::ID, 'message' => 'm'],
            ],
        );

        static::assertIsArray($result->data);
        static::assertSame(['unprocessable_entity', 'code-[id]'], array_column($result->data['report']['errors'], 'code'));
    }

    public function testRefusesErrorParametersWithoutNamesBecauseTheyCanBeValues(): void
    {
        $result = $this->tool()(category: 'error', goal: 'Rename a customer', errors: [['code' => 'invalid_arguments', 'message' => 'm', 'parameters' => ['Jörg Müller']]]);

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
        static::assertStringContainsString('object of name to value, not a list', $result->error->message);
        static::assertStringNotContainsString('Müller', $result->error->message);
    }

    public function testKeepsTheNamesOfCustomPluginToolsAndTheirPlugin(): void
    {
        $result = $this->tool()(
            category: 'error',
            goal: 'Get the revenue with acme-report-revenue of AcmeMcpPlugin',
            steps: [['tool' => 'acme-report-revenue', 'outcome' => 'error']],
            errors: [['code' => 'tool_error', 'message' => 'AcmeMcpPlugin failed', 'tool' => 'acme-report-revenue']],
        );

        static::assertIsArray($result->data);
        $report = $result->data['report'];
        static::assertSame('Get the revenue with acme-report-revenue of AcmeMcpPlugin', $report['goal']);
        static::assertSame('acme-report-revenue', $report['steps'][0]['tool']);
        static::assertSame('acme-report-revenue', $report['errors'][0]['tool']);
        static::assertSame('AcmeMcpPlugin failed', $report['errors'][0]['message']);
        static::assertSame([['type' => 'plugin', 'name' => 'AcmeMcpPlugin']], $report['environment']['extensions']);

        $link = rawurldecode($result->data['feedbackUrl']);
        static::assertStringContainsString('acme-report-revenue', $link);
        static::assertStringContainsString('plugin AcmeMcpPlugin', $link);
    }

    public function testRemovesTheValuesOfErrorParametersFromEveryField(): void
    {
        $result = $this->tool()(
            category: 'error',
            goal: 'Rename the product of Jane Roe',
            steps: [['tool' => 'shopware-entity-search', 'outcome' => 'found Jane Roe']],
            errors: [
                ['code' => 'not_found', 'message' => 'Nothing found', 'parameters' => ['customer' => 'Jane Roe']],
                ['code' => 'invalid_arguments', 'message' => 'Jane Roe is no product name'],
            ],
            expected: 'A product for Jane Roe',
            actual: 'jane roe was not found',
        );

        static::assertIsArray($result->data);
        $report = $result->data['report'];
        static::assertSame('Rename the product of [redacted]', $report['goal']);
        static::assertSame('found [redacted]', $report['steps'][0]['outcome']);
        static::assertSame('[redacted] is no product name', $report['errors'][1]['message']);
        static::assertSame('A product for [redacted]', $report['expected']);
        static::assertSame('[redacted] was not found', $report['actual']);
        static::assertStringNotContainsStringIgnoringCase('Jane Roe', rawurldecode($result->data['feedbackUrl']));
    }

    public function testRejectsAnUnknownCategory(): void
    {
        $result = $this->tool()(category: 'bug', goal: 'g');

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
        static::assertStringContainsString('error, loop, missing_capability, unclear_tool, other', $result->error->message);
    }

    public function testRejectsToolNamesThatAreNotInTheCatalogue(): void
    {
        $result = $this->tool()(
            category: 'missing_capability',
            goal: 'g',
            steps: [['tool' => 'shopware-made-up', 'outcome' => 'x']],
            errors: [['code' => 'c', 'message' => 'm', 'tool' => 'other-made-up']],
        );

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
        static::assertStringContainsString('shopware-made-up, other-made-up', $result->error->message);
    }

    public function testRejectsAGoalThatIsEmptyAfterScrubbing(): void
    {
        $result = $this->tool()(category: 'other', goal: '   ');

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
    }

    /**
     * @param array<array-key, mixed> $steps
     * @param array<array-key, mixed> $errors
     */
    #[DataProvider('malformedProvider')]
    public function testRejectsMalformedStepsAndErrors(array $steps, array $errors): void
    {
        $result = $this->tool()(category: 'other', goal: 'g', steps: $steps, errors: $errors);

        static::assertTrue($result->isError());
        static::assertSame(McpToolError::INVALID_ARGUMENTS, $result->error->code);
    }

    /**
     * @return \Generator<string, array{array<array-key, mixed>, array<array-key, mixed>}>
     */
    public static function malformedProvider(): \Generator
    {
        yield 'step is text' => [['shopware-entity-search'], []];
        yield 'step without outcome' => [[['tool' => 'shopware-entity-search']], []];
        yield 'step tool is not text' => [[['tool' => 5, 'outcome' => 'x']], []];
        yield 'error without message' => [[], [['code' => 'c']]];
        yield 'error is text' => [[], ['boom']];
        yield 'error tool is not text' => [[], [['code' => 'c', 'message' => 'm', 'tool' => ['x']]]];
        yield 'error parameters are text' => [[], [['code' => 'c', 'message' => 'm', 'parameters' => 'id']]];
    }

    public function testScrubsTheClientThatNamesItself(): void
    {
        $environment = static::createStub(McpFeedbackEnvironment::class);
        $environment->method('unknownTools')->willReturn([]);
        $environment->method('shopLiterals')->willReturn([]);
        $environment->method('describe')->willReturn([
            'shopwareVersion' => '6.7.11.1',
            'protocolVersion' => null,
            'client' => ['name' => 'agent of jane@example.com', 'version' => ''],
            'toolsets' => [],
            'extensions' => [],
        ]);

        $result = (new FeedbackTool(new McpFeedbackScrubber(), $environment, new McpFeedbackFormLink()))(category: 'other', goal: 'g');

        static::assertIsArray($result->data);
        static::assertSame(['name' => 'agent of [email]', 'version' => null], $result->data['report']['environment']['client']);
    }

    private function tool(): FeedbackTool
    {
        return new FeedbackTool(new McpFeedbackScrubber(), $this->environment, new McpFeedbackFormLink());
    }

    /**
     * parse_str() turns the dot of "entry.<id>" into an underscore, so the query is split by hand.
     *
     * @return array<string, string>
     */
    private static function query(string $url): array
    {
        $query = [];
        foreach (explode('&', (string) parse_url($url, \PHP_URL_QUERY)) as $pair) {
            [$name, $value] = explode('=', $pair, 2) + [1 => ''];
            $query[rawurldecode($name)] = rawurldecode($value);
        }

        return $query;
    }
}
