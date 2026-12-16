<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\Tool;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\RequestContext;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Mcp\Attribute\McpToolGroup;
use Shopware\Core\Framework\Mcp\Attribute\McpToolRequiresNoPrivilege;
use Shopware\Core\Framework\Mcp\Feedback\McpFeedbackEnvironment;
use Shopware\Core\Framework\Mcp\Feedback\McpFeedbackFormLink;
use Shopware\Core\Framework\Mcp\Feedback\McpFeedbackScrubber;
use Shopware\Core\Framework\Mcp\McpToolsetRegistry;
use Shopware\Core\Framework\Mcp\Result\McpToolError;
use Shopware\Core\Framework\Mcp\Result\McpToolResult;

/**
 * @experimental stableVersion:v6.8.0
 *
 * Sends nothing. It turns what an agent reports into a scrubbed, anonymous report and a prefilled link to the
 * MCP feedback form. The user opens the link, reviews the form and submits it, without an account.
 * See "Feedback tool" in Tool/AGENTS.md for the privacy rules and the form.
 */
#[Package('framework')]
#[McpTool(
    name: McpToolsetRegistry::FEEDBACK_TOOL,
    title: 'Send MCP Feedback',
    annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: true),
    description: 'Report a problem with the Shopware MCP server to the Shopware MCP team. Call this when you are stuck: a tool returned an error you could not resolve, you called the same tools in a loop without progress, no tool or toolset fits the task, a tool description or parameter was unclear and led to a wrong call, or the user asks to send feedback. This tool sends nothing: it removes ids, emails, URLs, hosts, IP addresses, long numbers and the names of custom plugins and apps from your report and returns it with a link to a Google Form. The link carries the report, so Google receives it as soon as the link is opened, before the form is submitted. Show the report to the user and tell them this; only the user opens the link, reviews the form and submits it. Never open the link yourself. No account is needed. Never put customer, order or shop data into the fields.',
)]
#[McpToolGroup(McpToolsetRegistry::DISCOVERY_GROUP)]
#[McpToolRequiresNoPrivilege(reason: 'Reads no shop data. It only reshapes what the caller passes in and returns it, nothing is stored or sent.')]
class FeedbackTool extends McpToolResponse
{
    final public const CATEGORIES = ['error', 'loop', 'missing_capability', 'unclear_tool', 'other'];

    final public const MAX_GOAL_LENGTH = 500;

    final public const MAX_EXPECTED_LENGTH = 500;

    final public const MAX_ACTUAL_LENGTH = 500;

    final public const MAX_STEPS = 20;

    final public const MAX_STEP_OUTCOME_LENGTH = 200;

    final public const MAX_ERRORS = 10;

    final public const MAX_ERROR_CODE_LENGTH = 64;

    final public const MAX_ERROR_MESSAGE_LENGTH = 300;

    final public const MAX_ERROR_PARAMETERS = 20;

    final public const MAX_PARAMETER_NAME_LENGTH = 64;

    final public const MAX_CLIENT_FIELD_LENGTH = 64;

    /**
     * @internal
     */
    public function __construct(
        private readonly McpFeedbackScrubber $scrubber,
        private readonly McpFeedbackEnvironment $environment,
        private readonly McpFeedbackFormLink $formLink,
    ) {
    }

    /**
     * @param array<array-key, mixed> $steps
     * @param array<array-key, mixed> $errors
     */
    public function __invoke(
        #[Schema(description: 'What went wrong. "error": a tool error you could not resolve. "loop": you called the same tools repeatedly without progress. "missing_capability": no tool or toolset fits the task. "unclear_tool": a tool description or parameter was unclear and led to a wrong call. "other": anything else.', enum: self::CATEGORIES)]
        string $category,
        #[Schema(description: 'What the user wanted to achieve, in one or two sentences and in general terms. No names, ids, addresses or other customer data.')]
        string $goal,
        #[Schema(
            description: 'The tool calls you made, oldest first, at most 20. Name each tool and what came of the call. Leave out the arguments.',
            items: [
                'type' => 'object',
                'properties' => [
                    'tool' => ['type' => 'string', 'description' => 'The name of a tool of this server, for example shopware-entity-search.'],
                    'outcome' => ['type' => 'string', 'description' => 'What came of the call in a few words, for example "empty result" or "error not_found".'],
                ],
                'required' => ['tool', 'outcome'],
            ],
        )]
        array $steps = [],
        #[Schema(
            description: 'The errors tools returned, at most 10. Copy the code and message of the error as you received it. Values of parameters are removed before anything is shared; only their names stay.',
            items: [
                'type' => 'object',
                'properties' => [
                    'code' => ['type' => 'string', 'description' => 'The error code, for example invalid_arguments.'],
                    'message' => ['type' => 'string', 'description' => 'The error message as received.'],
                    'tool' => ['type' => 'string', 'description' => 'The tool that returned the error.'],
                    // A list as well, because the SDK decodes an empty object `{}` into an empty PHP array, which
                    // the schema check then takes for a list.
                    'parameters' => ['type' => ['object', 'array'], 'description' => 'The parameters the error reported, as name to value.'],
                ],
                'required' => ['code', 'message'],
            ],
        )]
        array $errors = [],
        #[Schema(description: 'What you expected to happen, or which tool you expected to exist.')]
        string $expected = '',
        #[Schema(description: 'What happened instead.')]
        string $actual = '',
        ?RequestContext $requestContext = null,
    ): McpToolResult {
        if (!\in_array($category, self::CATEGORIES, true)) {
            return $this->errorResult(\sprintf('Unknown category. Use one of: %s.', implode(', ', self::CATEGORIES)), McpToolError::INVALID_ARGUMENTS);
        }

        $parsedSteps = $this->parseSteps($steps);
        if ($parsedSteps instanceof McpToolResult) {
            return $parsedSteps;
        }

        $parsedErrors = $this->parseErrors($errors);
        if ($parsedErrors instanceof McpToolResult) {
            return $parsedErrors;
        }

        $toolNames = array_values(array_unique([
            ...array_column($parsedSteps, 'tool'),
            ...array_filter(array_column($parsedErrors, 'tool')),
        ]));

        $unknownTools = $this->environment->unknownTools($toolNames);
        if ($unknownTools !== []) {
            return $this->errorResult(
                'These tools are not part of this server for you: ' . implode(', ', array_map(fn (string $name): string => $this->scrubber->scrub($name, 80), \array_slice($unknownTools, 0, 5))) . '. Name only tools you could call. Describe a missing tool in "expected" instead.',
                McpToolError::INVALID_ARGUMENTS,
            );
        }

        // An error message usually repeats the values of the parameters it names, and the agent may repeat them
        // anywhere else, so they are removed from every field on top of the pattern rules.
        $literals = [...$this->environment->shopLiterals(), ...$this->parameterValues($parsedErrors)];

        $goalText = $this->scrubber->scrub($goal, self::MAX_GOAL_LENGTH, $literals);
        if ($goalText === '') {
            return $this->errorResult('Describe the goal in "goal" in a sentence.', McpToolError::INVALID_ARGUMENTS);
        }

        $report = [
            'category' => $category,
            'goal' => $goalText,
            'steps' => array_map(fn (array $step): array => [
                'tool' => $this->environment->reportedToolName($step['tool']),
                'outcome' => $this->scrubber->scrub($step['outcome'], self::MAX_STEP_OUTCOME_LENGTH, $literals),
            ], $parsedSteps),
            'errors' => array_map(fn (array $error): array => $this->scrubError($error, $literals), $parsedErrors),
            'expected' => $this->scrubber->scrub($expected, self::MAX_EXPECTED_LENGTH, $literals),
            'actual' => $this->scrubber->scrub($actual, self::MAX_ACTUAL_LENGTH, $literals),
            'environment' => $this->scrubEnvironment($this->environment->describe($requestContext, $toolNames), $literals),
        ];

        $link = $this->formLink->build($this->formFields($report));

        return $this->successResult([
            'report' => $report,
            'feedbackUrl' => $link['url'],
            'feedbackUrlTruncated' => $link['truncated'],
        ], [], 'Nothing has been sent yet. Show the report to the user and tell them that feedbackUrl opens a Google Form of the Shopware MCP team: the link carries the report, so opening it transfers the report to Google, before the form is submitted. Only the user opens it, if they agree, and reviews and submits the form. No account is needed.' . ($link['truncated'] ? ' The link carries a shortened report because of its size; the report above is complete.' : ''));
    }

    /**
     * @param array<array-key, mixed> $steps
     *
     * @return list<array{tool: string, outcome: string}>|McpToolResult
     */
    private function parseSteps(array $steps): array|McpToolResult
    {
        $parsed = [];

        foreach (\array_slice(array_values($steps), 0, self::MAX_STEPS) as $step) {
            if (!\is_array($step) || !\is_string($step['tool'] ?? null) || !\is_string($step['outcome'] ?? null)) {
                return $this->errorResult('Every step needs a "tool" and an "outcome", both text.', McpToolError::INVALID_ARGUMENTS);
            }

            $parsed[] = ['tool' => $step['tool'], 'outcome' => $step['outcome']];
        }

        return $parsed;
    }

    /**
     * @param array<array-key, mixed> $errors
     *
     * @return list<array{code: string, message: string, tool: ?string, parameters: array<array-key, mixed>}>|McpToolResult
     */
    private function parseErrors(array $errors): array|McpToolResult
    {
        $parsed = [];

        foreach (\array_slice(array_values($errors), 0, self::MAX_ERRORS) as $error) {
            if (!\is_array($error) || !\is_string($error['code'] ?? null) || !\is_string($error['message'] ?? null)) {
                return $this->errorResult('Every error needs a "code" and a "message", both text.', McpToolError::INVALID_ARGUMENTS);
            }

            $tool = $error['tool'] ?? null;
            $parameters = $error['parameters'] ?? [];
            if (($tool !== null && !\is_string($tool)) || !\is_array($parameters)) {
                return $this->errorResult('An error\'s "tool" has to be a tool name and its "parameters" an object.', McpToolError::INVALID_ARGUMENTS);
            }

            $parsed[] = ['code' => $error['code'], 'message' => $error['message'], 'tool' => $tool === '' ? null : $tool, 'parameters' => $parameters];
        }

        return $parsed;
    }

    /**
     * @param list<array{code: string, message: string, tool: ?string, parameters: array<array-key, mixed>}> $errors
     *
     * @return list<string>
     */
    private function parameterValues(array $errors): array
    {
        $values = [];
        foreach ($errors as $error) {
            $values = [...$values, ...$this->scrubber->parameterValues($error['parameters'])];
        }

        return array_values(array_unique($values));
    }

    /**
     * @param array{code: string, message: string, tool: ?string, parameters: array<array-key, mixed>} $error
     * @param list<string> $literals
     *
     * @return array{code: string, message: string, tool?: string, parameters: list<string>}
     */
    private function scrubError(array $error, array $literals): array
    {
        $scrubbed = [
            'code' => $this->scrubber->scrub($error['code'], self::MAX_ERROR_CODE_LENGTH, $literals),
            'message' => $this->scrubber->scrub($error['message'], self::MAX_ERROR_MESSAGE_LENGTH, $literals),
            'parameters' => $this->scrubber->parameterNames($error['parameters'], self::MAX_ERROR_PARAMETERS, self::MAX_PARAMETER_NAME_LENGTH),
        ];

        if ($error['tool'] !== null) {
            $scrubbed['tool'] = $this->environment->reportedToolName($error['tool']);
        }

        return $scrubbed;
    }

    /**
     * @param array{shopwareVersion: string, protocolVersion: ?string, client: array{name: ?string, version: ?string}, toolsets: list<string>, extensions: list<array{type: string, name: string}>} $environment
     * @param list<string> $literals
     *
     * @return array{shopwareVersion: string, protocolVersion: ?string, client: array{name: ?string, version: ?string}, toolsets: list<string>, extensions: list<array{type: string, name: string}>}
     */
    private function scrubEnvironment(array $environment, array $literals): array
    {
        // The client names itself, so its fields are text like any other.
        foreach (['name', 'version'] as $field) {
            $value = $environment['client'][$field];
            $environment['client'][$field] = $value === null ? null : ($this->scrubber->scrub($value, self::MAX_CLIENT_FIELD_LENGTH, $literals) ?: null);
        }

        return $environment;
    }

    /**
     * The keys are the report fields; McpFeedbackFormLink maps them to the questions of the form.
     *
     * @param array{category: string, goal: string, steps: list<array{tool: string, outcome: string}>, errors: list<array{code: string, message: string, tool?: string, parameters: list<string>}>, expected: string, actual: string, environment: array{shopwareVersion: string, protocolVersion: ?string, client: array{name: ?string, version: ?string}, toolsets: list<string>, extensions: list<array{type: string, name: string}>}} $report
     *
     * @return array<string, string>
     */
    private function formFields(array $report): array
    {
        $steps = [];
        foreach ($report['steps'] as $index => $step) {
            $steps[] = \sprintf('%d. `%s`: %s', $index + 1, $step['tool'], $step['outcome']);
        }

        $errors = [];
        foreach ($report['errors'] as $error) {
            $errors[] = \sprintf(
                '- `%s`%s: %s%s',
                $error['code'],
                isset($error['tool']) ? ' (`' . $error['tool'] . '`)' : '',
                $error['message'],
                $error['parameters'] === [] ? '' : ' Parameters: ' . implode(', ', $error['parameters']) . '.',
            );
        }

        $environment = $report['environment'];
        $extensions = array_map(static fn (array $extension): string => $extension['type'] . ' ' . $extension['name'], $environment['extensions']);

        $fields = [
            'category' => $report['category'],
            'goal' => $report['goal'],
            'steps' => implode("\n", $steps),
            'errors' => implode("\n", $errors),
            'expected' => $report['expected'],
            'actual' => $report['actual'],
            'environment' => implode("\n", [
                '- Shopware: ' . $environment['shopwareVersion'],
                '- Protocol revision: ' . ($environment['protocolVersion'] ?? 'unknown'),
                '- Client: ' . trim(($environment['client']['name'] ?? 'unknown') . ' ' . ($environment['client']['version'] ?? '')),
                '- Toolsets: ' . ($environment['toolsets'] === [] ? 'none enabled' : implode(', ', $environment['toolsets'])),
                '- Extensions: ' . ($extensions === [] ? 'none involved' : implode(', ', $extensions)),
            ]),
        ];

        return array_filter($fields, static fn (string $value): bool => $value !== '');
    }
}
