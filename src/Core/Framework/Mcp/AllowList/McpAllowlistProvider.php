<?php declare(strict_types=1);

namespace Shopware\Core\Framework\Mcp\AllowList;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Api\Util\AccessKeyHelper;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * @experimental stableVersion:v6.8.0
 *
 * Reads the per-principal MCP allowlist from the database for the current request.
 *
 * Auth mode → allowlist resolution:
 * - User access key (SWUA...) → user.mcp_allowlist via user_id lookup
 * - Integration access key (SWIA...) → integration.mcp_allowlist
 * - Integration + sw-app-user-id (Copilot) → intersect(integration, user)
 * - Bearer JWT, password grant → user.mcp_allowlist via ATTRIBUTE_OAUTH_USER_ID
 * - Bearer JWT, client_credentials → integration.mcp_allowlist via ATTRIBUTE_OAUTH_CLIENT_ID
 * - Admin users (admin=true) → always unrestricted regardless of auth mode
 *
 * That administrator bypass is the only path to an unrestricted allowlist; every other principal
 * needs an explicit selection. The full rule, and why the discovery meta-tools are exempt, is in
 * the allowlist section of Mcp/AGENTS.md.
 */
#[Package('framework')]
class McpAllowlistProvider
{
    /**
     * @param array<string, list<string>> $toolDependencies tool-name => [dep-name, ...]
     *
     * @internal
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly RequestStack $requestStack,
        private readonly array $toolDependencies = [],
    ) {
    }

    /**
     * @return list<string>|null null = all tools allowed; array = restrict to listed names
     */
    public function toolsForCurrentRequest(): ?array
    {
        return $this->forCurrentRequest()->tools;
    }

    /**
     * @return list<string>|null null = all resources allowed; array = restrict to listed URIs
     */
    public function resourcesForCurrentRequest(): ?array
    {
        return $this->forCurrentRequest()->resources;
    }

    /**
     * @return list<string>|null null = all prompts allowed; array = restrict to listed names
     */
    public function promptsForCurrentRequest(): ?array
    {
        return $this->forCurrentRequest()->prompts;
    }

    public function forCurrentRequest(): McpAllowlist
    {
        $request = $this->requestStack->getMainRequest();

        // Outside the request cycle there is no principal *and* no response being built for one, so
        // there is nothing to close off. Blocking here would only empty McpToolsetRegistry for CLI
        // and container-direct callers. The fail-closed case is a request whose principal cannot be
        // resolved, handled at the end of this method.
        if ($request === null) {
            return McpAllowlist::unrestricted();
        }

        $clientId = $request->attributes->getString(PlatformRequest::ATTRIBUTE_OAUTH_CLIENT_ID);

        if ($clientId !== '') {
            try {
                $origin = AccessKeyHelper::getOrigin($clientId);
            } catch (\Throwable) {
                // Unknown prefix (e.g. 'administration' for password-grant JWTs) — fall through to bearer JWT path.
                $origin = '';
            }

            if ($origin === 'user') {
                return $this->forUserAccessKey($clientId);
            }

            if ($origin === 'integration') {
                $appUserId = $request->headers->get(PlatformRequest::HEADER_APP_USER_ID);
                if ($appUserId !== null && Uuid::isValid($appUserId)) {
                    return $this->intersect(
                        $this->forAccessKey($clientId),
                        $this->forUserId($appUserId),
                    );
                }

                return $this->forAccessKey($clientId);
            }
        }

        // Bearer JWT (password grant): ATTRIBUTE_OAUTH_CLIENT_ID = 'administration'
        $userId = $request->attributes->getString(PlatformRequest::ATTRIBUTE_OAUTH_USER_ID);
        if ($userId !== '' && Uuid::isValid($userId)) {
            return $this->forUserId($userId);
        }

        return McpAllowlist::blocked();
    }

    public function forAccessKey(string $accessKey): McpAllowlist
    {
        $json = $this->connection->fetchOne(
            'SELECT `mcp_allowlist` FROM `integration` WHERE `access_key` = :key AND `deleted_at` IS NULL',
            ['key' => $accessKey],
        );

        // No bypass here, not even for an integration flagged `admin`: that flag only waives ACL.
        return $this->fromAllowlist(McpAllowlist::restrictedFromJson(\is_string($json) ? $json : null));
    }

    public function forUserId(string $userId): McpAllowlist
    {
        $row = $this->connection->fetchAssociative(
            'SELECT `mcp_allowlist`, `admin` FROM `user` WHERE `id` = :id AND `active` = 1',
            ['id' => Uuid::fromHexToBytes($userId)],
        );

        // Unknown or inactive: not a verified administrator, so no bypass.
        if ($row === false) {
            return McpAllowlist::blocked();
        }

        // Admin users bypass ACL checks — mirror that for MCP allowlist.
        if ((bool) $row['admin']) {
            return McpAllowlist::unrestricted();
        }

        return $this->fromAllowlist(McpAllowlist::restrictedFromJson(\is_string($row['mcp_allowlist']) ? $row['mcp_allowlist'] : null));
    }

    private function forUserAccessKey(string $accessKey): McpAllowlist
    {
        $userId = $this->connection->fetchOne(
            'SELECT `user_id` FROM `user_access_key` WHERE `access_key` = :key',
            ['key' => $accessKey],
        );

        if (!\is_string($userId) || $userId === '') {
            return McpAllowlist::blocked();
        }

        return $this->forUserId(Uuid::fromBytesToHex($userId));
    }

    private function fromAllowlist(McpAllowlist $allowlist): McpAllowlist
    {
        return new McpAllowlist(
            tools: $allowlist->tools !== null ? $this->expandWithDependencies($allowlist->tools) : null,
            resources: $allowlist->resources,
            prompts: $allowlist->prompts,
        );
    }

    /**
     * Expands the tool allowlist with all transitive dependencies so a tool is never
     * blocked when a peer it functionally requires is not explicitly listed.
     *
     * @param list<string> $allowlist
     *
     * @return list<string>
     */
    private function expandWithDependencies(array $allowlist): array
    {
        $expanded = array_flip($allowlist);
        $queue = $allowlist;

        while ($queue !== []) {
            $toolName = array_shift($queue);

            foreach ($this->toolDependencies[$toolName] ?? [] as $dependency) {
                if (!isset($expanded[$dependency])) {
                    $expanded[$dependency] = true;
                    $queue[] = $dependency;
                }
            }
        }

        return array_keys($expanded);
    }

    private function intersect(McpAllowlist $a, McpAllowlist $b): McpAllowlist
    {
        return new McpAllowlist(
            tools: $this->intersectList($a->tools, $b->tools),
            resources: $this->intersectResources($a->resources, $b->resources),
            prompts: $this->intersectList($a->prompts, $b->prompts),
        );
    }

    /**
     * A resource template in one list covers the concrete URIs of the other, so the intersection keeps
     * every entry that the other list allows, not only the identical strings. A template entry stays only when
     * a template of the other list covers all of its URIs, never because it reads like a URI of that template.
     *
     * @param list<string>|null $a
     * @param list<string>|null $b
     *
     * @return list<string>|null
     */
    private function intersectResources(?array $a, ?array $b): ?array
    {
        if ($a === null || $b === null) {
            return $this->intersectList($a, $b);
        }

        return array_values(array_unique(array_merge(
            $this->resourcesAllowedBy($a, $b),
            $this->resourcesAllowedBy($b, $a),
        )));
    }

    /**
     * @param list<string> $entries
     * @param list<string> $other
     *
     * @return list<string>
     */
    private function resourcesAllowedBy(array $entries, array $other): array
    {
        return array_values(array_filter(
            $entries,
            static fn (string $entry): bool => McpResourceUriMatcher::isTemplate($entry)
                ? McpResourceUriMatcher::isTemplateCovered($entry, $other)
                : McpResourceUriMatcher::isAllowed($entry, $other),
        ));
    }

    /**
     * @param list<string>|null $a
     * @param list<string>|null $b
     *
     * @return list<string>|null
     */
    private function intersectList(?array $a, ?array $b): ?array
    {
        if ($a === null && $b === null) {
            return null;
        }
        if ($a === null) {
            return $b;
        }
        if ($b === null) {
            return $a;
        }

        return array_values(array_intersect($a, $b));
    }
}
