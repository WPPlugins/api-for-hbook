<?php
/**
 * OAuth 2.0 Protected Resource Metadata builder (RFC 9728) and the
 * RFC 6750 WWW-Authenticate challenge pointing at it.
 *
 * Pure PHP (WordPress-free). MCP clients discover the authorization path
 * from a 401 challenge: the Bearer challenge carries a resource_metadata
 * URL, whose document lists the authorization servers for this resource
 * and the scopes it speaks. The plugin itself stays a resource server —
 * API keys today, OAuth bearer tokens later; this metadata is the
 * discovery surface both client types read.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class ProtectedResourceMetadata
{
    /** Scopes this resource understands (key scopes and OAuth scopes alike). */
    public const SCOPES = ['read', 'quote', 'book'];

    /**
     * @param string $resource canonical resource identifier (RFC 8707)
     * @param list<string> $authorizationServers issuer URLs (RFC 8414)
     * @param list<string> $scopes supported scopes
     * @return array{resource: string, authorization_servers: list<string>,
     *               scopes_supported: list<string>, bearer_methods_supported: list<string>}
     */
    public static function build(
        string $resource,
        array $authorizationServers,
        array $scopes = self::SCOPES
    ): array {
        $servers = [];
        foreach ($authorizationServers as $server) {
            $server = trim((string) $server);
            if ($server !== '' && !in_array($server, $servers, true)) {
                $servers[] = $server;
            }
        }
        return [
            'resource' => $resource,
            'authorization_servers' => $servers,
            'scopes_supported' => array_values($scopes),
            'bearer_methods_supported' => ['header'],
        ];
    }

    /**
     * The WWW-Authenticate value for a 401 (RFC 6750 §3; the
     * resource_metadata parameter is RFC 9728 §5). The URL is stripped of
     * anything that could break or inject response headers.
     */
    public static function challenge(string $resourceMetadataUrl): string
    {
        $url = str_replace(["\r", "\n", '"'], '', $resourceMetadataUrl);
        return 'Bearer resource_metadata="' . $url . '"';
    }
}
