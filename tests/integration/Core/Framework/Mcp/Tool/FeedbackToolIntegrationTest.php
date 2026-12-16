<?php declare(strict_types=1);

namespace Shopware\Tests\Integration\Core\Framework\Mcp\Tool;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Feedback\McpFeedbackFormLink;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Calls shopware-mcp-feedback through the real Admin endpoint: the tool is listed, the injected request context
 * reaches it, and nothing that identifies the shop or the caller ends up in what it returns.
 *
 * @internal
 */
#[Package('framework')]
class FeedbackToolIntegrationTest extends TestCase
{
    use AdminApiTestBehaviour;
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    private const ID = '0190a1b2c3d44e5f8a9b0c1d2e3f4a5b';

    public function testTheSwitchIsOnByDefault(): void
    {
        static::assertTrue(static::getContainer()->getParameter('shopware.mcp.feedback_tool_enabled'));
    }

    public function testReturnsAnAnonymousReportWithTheServerSideEnvironment(): void
    {
        $browser = $this->getBrowser();
        $sessionId = $this->initialize($browser);

        $result = $this->callTool($browser, $sessionId, [
            'category' => 'error',
            'goal' => 'Rename product ' . self::ID . ' for jane@example.com',
            'steps' => [
                ['tool' => 'shopware-tool-search', 'outcome' => 'found shopware-entity-upsert'],
                ['tool' => 'shopware-entity-upsert', 'outcome' => 'error invalid_arguments'],
            ],
            'errors' => [[
                'code' => 'invalid_arguments',
                'message' => 'Field "name" is invalid on ' . self::ID,
                'tool' => 'shopware-entity-upsert',
                'parameters' => ['productId' => self::ID],
            ]],
            'expected' => 'The product is renamed',
            'actual' => 'An error',
        ]);

        static::assertFalse($result['isError'] ?? false, (string) json_encode($result));
        $report = $result['structuredContent']['report'] ?? null;
        static::assertIsArray($report, (string) json_encode($result));

        static::assertSame('Rename product [redacted] for [email]', $report['goal']);
        static::assertSame(['productId'], $report['errors'][0]['parameters']);
        static::assertSame('feedback-tool-integration-test', $report['environment']['client']['name']);
        static::assertSame('1.0', $report['environment']['client']['version']);
        static::assertSame('2025-11-25', $report['environment']['protocolVersion']);
        static::assertIsString($report['environment']['shopwareVersion']);
        $feedbackUrl = $result['structuredContent']['feedbackUrl'] ?? null;
        static::assertIsString($feedbackUrl);
        static::assertStringStartsWith(McpFeedbackFormLink::FORM_URL . '?usp=pp_url&', $feedbackUrl);
        static::assertStringContainsString('&entry.46660091=Rename%20product%20%5Bredacted%5D%20for%20%5Bemail%5D', $feedbackUrl);
        static::assertFalse($result['structuredContent']['feedbackUrlTruncated']);

        // The report leaves the shop in the link, so neither the shop, the caller nor an id may be in the result or the link.
        $everything = rawurldecode((string) json_encode($result));
        foreach ([$browser->getRequest()->getHost(), self::ID, 'jane@example.com'] as $identifying) {
            static::assertStringNotContainsString($identifying, $everything);
        }
        static::assertDoesNotMatchRegularExpression('/[0-9a-f]{32}/i', $everything, 'no id of any kind may be part of the report');
    }

    public function testAcceptsAnErrorWithEmptyParameters(): void
    {
        $browser = $this->getBrowser();
        $sessionId = $this->initialize($browser);

        // `{}` arrives as an empty PHP array, which the schema check of the SDK takes for a list.
        $result = $this->callTool($browser, $sessionId, [
            'category' => 'error',
            'goal' => 'Search products',
            'errors' => [['code' => 'invalid_arguments', 'message' => 'Bad criteria', 'parameters' => new \stdClass()]],
        ]);

        static::assertFalse($result['isError'] ?? false, (string) json_encode($result));
        static::assertSame([], $result['structuredContent']['report']['errors'][0]['parameters'] ?? null, (string) json_encode($result));
    }

    public function testRemovesTheHostsOfTheSalesChannelDomains(): void
    {
        $updated = static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE `sales_channel_domain` SET `url` = :url LIMIT 1',
            ['url' => 'https://meinshop.at/de'],
        );
        static::assertSame(1, $updated, 'the test needs a sales channel domain');

        $browser = $this->getBrowser();
        $sessionId = $this->initialize($browser);

        $result = $this->callTool($browser, $sessionId, [
            'category' => 'other',
            'goal' => 'Change the theme of meinshop.at',
        ]);

        static::assertFalse($result['isError'] ?? false, (string) json_encode($result));
        static::assertSame('Change the theme of [redacted]', $result['structuredContent']['report']['goal'] ?? null);
        static::assertStringNotContainsString('meinshop.at', rawurldecode((string) json_encode($result)));
    }

    public function testRejectsAToolThatIsNotInTheCatalogue(): void
    {
        $browser = $this->getBrowser();
        $sessionId = $this->initialize($browser);

        $result = $this->callTool($browser, $sessionId, [
            'category' => 'other',
            'goal' => 'g',
            'steps' => [['tool' => 'shopware-made-up', 'outcome' => 'x']],
        ]);

        static::assertTrue($result['isError'] ?? false, (string) json_encode($result));
        static::assertSame('invalid_arguments', $result['structuredContent']['error']['code'] ?? null);
    }

    private function initialize(KernelBrowser $browser): string
    {
        $browser->request('POST', '/api/_mcp', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
            'jsonrpc' => '2.0',
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'feedback-tool-integration-test', 'version' => '1.0'],
            ],
            'id' => 1,
        ], \JSON_THROW_ON_ERROR));

        $sessionId = $browser->getResponse()->headers->get('mcp-session-id');
        static::assertIsString($sessionId, 'initialize did not return an MCP session id: ' . $browser->getInternalResponse()->getContent());

        return $sessionId;
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function callTool(KernelBrowser $browser, string $sessionId, array $arguments): array
    {
        $browser->request('POST', '/api/_mcp', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_MCP_SESSION_ID' => $sessionId], json_encode([
            'jsonrpc' => '2.0',
            'method' => 'tools/call',
            'params' => ['name' => 'shopware-mcp-feedback', 'arguments' => $arguments],
            'id' => 2,
        ], \JSON_THROW_ON_ERROR));

        $content = $browser->getInternalResponse()->getContent();
        static::assertSame(200, $browser->getResponse()->getStatusCode(), $content);

        $message = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        static::assertIsArray($message);
        static::assertIsArray($message['result'] ?? null, $content);

        return $message['result'];
    }
}
