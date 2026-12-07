<?php
/**
 * OAuth 2.0 Protected Resource Metadata discovery (RFC 9728): the
 * /.well-known/oauth-protected-resource lookup (with path suffixes, one
 * document per resource — the REST API and the MCP endpoint), the REST
 * fallback (GET /hbook-ai/v1/oauth-protected-resource.json) and the
 * RFC 6750 WWW-Authenticate challenges that point clients at it.
 *
 * The plugin is the resource server: this metadata advertises where
 * authorization happens (the 'hbook_ai_authorization_servers' filter,
 * empty until an authorization server is configured) and which scopes it
 * speaks. /.well-known/oauth-protected-resource is front-end routing like
 * the ARD manifest — rewrite rule + query var + an early template_redirect
 * responder — and thus needs pretty permalinks; on plain-permalink sites
 * the REST fallback is the canonical location (and what the 401
 * challenges reference).
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class ProtectedResourceController
{
    public const WELL_KNOWN_VAR = 'hbook_ai_oauth_pr';

    private const WELL_KNOWN_PREFIX = '/.well-known/oauth-protected-resource';
    private const WELL_KNOWN_PATTERN = '^\.well-known/oauth-protected-resource(?:/(.*))?$';
    private const REST_ROUTE = '/oauth-protected-resource.json';

    /**
     * The /.well-known rewrite (run on init and before flushing).
     */
    public static function registerRewriteRules(): void
    {
        \add_rewrite_rule(self::WELL_KNOWN_PATTERN, 'index.php?' . self::WELL_KNOWN_VAR . '=1', 'top');
    }

    public function registerRoutes(): void
    {
        \register_rest_route(RestController::NAMESPACE_V1, self::REST_ROUTE, [
            [
                'methods' => 'GET',
                'callback' => [$this, 'serveMetadata'],
                'permission_callback' => '__return_true', // public discovery metadata
                'args' => [
                    'resource' => [
                        'description' => 'Resource identifier to describe (RFC 8707). '
                            . 'Default: the REST API itself. Recognized values: the API base '
                            . 'URL and the MCP endpoint URL.',
                        'type' => 'string',
                    ],
                ],
            ],
        ]);
        // rest_request_after_callbacks (not rest_post_dispatch): the latter
        // fires only in serve_request() — internal dispatches via
        // rest_do_request() would miss the challenge.
        \add_filter('rest_request_after_callbacks', [$this, 'attachChallenge'], 10, 3);
    }

    /**
     * Every 401 in the namespace carries a Bearer challenge pointing at
     * this resource's metadata (RFC 6750 §3 + RFC 9728 §5): that is how
     * MCP clients find the authorization path. Applies to API-key
     * rejections too — the challenge shape is the same.
     *
     * @param mixed $response WP_Error or WP_REST_Response at this point
     * @param mixed $handler route handler (unused)
     * @return mixed response of the same shape the filter received
     */
    public function attachChallenge($response, $handler, WP_REST_Request $request)
    {
        if (strpos($request->get_route(), '/' . RestController::NAMESPACE_V1) !== 0) {
            return $response;
        }
        if ($response instanceof WP_Error) {
            // Convert exactly as the REST server would (error_to_response
            // considers every error code's data for the status) so the 401
            // check matches core; non-401 errors keep their WP_Error shape.
            $converted = \rest_convert_error_to_response($response);
            if ($converted->get_status() !== 401) {
                return $response;
            }
            $response = $converted;
        } elseif ($response instanceof WP_REST_Response) {
            if ($response->get_status() !== 401) {
                return $response;
            }
        } else {
            return $response;
        }
        $resource = $request->get_route() === '/' . RestController::NAMESPACE_V1 . McpController::ROUTE
            ? self::mcpUrl()
            : self::apiUrl();
        $response->header('WWW-Authenticate', ProtectedResourceMetadata::challenge(self::metadataUrl($resource)));
        return $response;
    }

    /**
     * REST fallback for the well-known lookup (always reachable, pretty
     * permalinks or not — which is why the 401 challenges reference it).
     *
     * @return WP_REST_Response|WP_Error
     */
    public function serveMetadata(WP_REST_Request $request)
    {
        $requested = (string) $request->get_param('resource');
        $resource = $requested === '' ? self::apiUrl() : $requested;
        $doc = $this->metadata($resource);
        if ($doc === null) {
            return new WP_Error('not_found', 'Unknown resource identifier.', ['status' => 404]);
        }
        return new WP_REST_Response($doc, 200, ['Access-Control-Allow-Origin' => '*']);
    }

    /**
     * Serve /.well-known/oauth-protected-resource[/suffix] (template_redirect,
     * early so canonical redirects never see the request). The suffix is the
     * resource's path (RFC 9728 §3.1): /wp-json/hbook-ai/v1/mcp describes
     * the MCP endpoint, /wp-json/hbook-ai/v1 (and the bare path) the API.
     * The query var alone must not trigger it on arbitrary URLs.
     */
    public function serveWellKnown(): void
    {
        if ((string) \get_query_var(self::WELL_KNOWN_VAR) === '') {
            return;
        }
        $path = (string) wp_parse_url(
            (string) esc_url_raw(wp_unslash((string) ($_SERVER['REQUEST_URI'] ?? ''))),
            PHP_URL_PATH
        );
        $prefix = self::WELL_KNOWN_PREFIX;
        if ($path !== $prefix && !str_starts_with($path, $prefix . '/')) {
            return;
        }
        $resource = $this->resourceForSuffix(ltrim(substr($path, strlen($prefix)), '/'));
        \header('Content-Type: application/json; charset=UTF-8');
        \header('Access-Control-Allow-Origin: *');
        if ($resource === null) {
            \status_header(404);
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static JSON on a JSON endpoint.
            echo \wp_json_encode([
                'code' => 'not_found',
                'message' => 'Unknown resource identifier.',
                'data' => ['status' => 404, 'details' => []],
            ]);
            exit;
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static JSON metadata on a JSON endpoint.
        echo \wp_json_encode($this->metadata($resource));
        exit;
    }

    /**
     * Resource identifier for a well-known path suffix. The suffix is the
     * resource's own path (RFC 9728 §3.1), matched exactly at segment
     * boundaries — with tolerance for the wp-json segment and
     * subdirectory prefixes; the bare path describes the API as a
     * convenience. The documents themselves always state the canonical
     * identifier, so probing hands out no reflected content.
     */
    private function resourceForSuffix(string $suffix): ?string
    {
        $suffix = trim($suffix, '/');
        if ($suffix === '') {
            return self::apiUrl();
        }
        if (preg_match('#^(?:.+/)?hbook-ai/v1/mcp$#', $suffix) === 1) {
            return self::mcpUrl();
        }
        if (preg_match('#^(?:.+/)?hbook-ai/v1$#', $suffix) === 1) {
            return self::apiUrl();
        }
        return null;
    }

    /**
     * @return array<string, mixed>|null null for unknown resource identifiers
     */
    private function metadata(string $resource): ?array
    {
        if (!in_array($resource, [self::apiUrl(), self::mcpUrl()], true)) {
            return null;
        }
        return ProtectedResourceMetadata::build($resource, $this->authorizationServers());
    }

    /**
     * The authorization servers for this resource. Empty by default: the
     * plugin validates API keys itself today and becomes an OAuth
     * resource server in a later phase; until an issuer is configured
     * (via this filter) the metadata advertises none.
     *
     * @return list<string>
     */
    private function authorizationServers(): array
    {
        $servers = [];
        foreach ((array) \apply_filters('hbook_ai_authorization_servers', []) as $server) {
            $server = trim((string) $server);
            if ($server !== '') {
                $servers[] = $server;
            }
        }
        return $servers;
    }

    public static function apiUrl(): string
    {
        return rtrim((string) \rest_url(RestController::NAMESPACE_V1), '/');
    }

    public static function mcpUrl(): string
    {
        return self::apiUrl() . McpController::ROUTE;
    }

    private static function metadataUrl(string $resource): string
    {
        return \rest_url(RestController::NAMESPACE_V1 . self::REST_ROUTE)
            . '?resource=' . rawurlencode($resource);
    }
}
