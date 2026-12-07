<?php
/**
 * Agentic discovery endpoints: the ARD manifest (/.well-known/ard.json with
 * a REST fallback at /ard.json) and the OpenAPI document it advertises
 * (/openapi.json).
 *
 * The manifest is public, static metadata (ARD crawlers arrive without
 * API keys) and is served with the CORS header the ARD publishing rules
 * require. /.well-known/ard.json is routed via a rewrite rule and thus
 * needs pretty permalinks; on plain-permalink sites the REST fallback is
 * the canonical location (ARD allows one redirect).
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class ArdController
{
    public const WELL_KNOWN_VAR = 'hbook_ai_ard';

    private const WELL_KNOWN_PATTERN = '^\.well-known/ard\.json$';
    private const OPENAPI_FILE = 'swagger.json';

    private McpToolRegistry $registry;

    public function __construct(?McpToolRegistry $registry = null)
    {
        $this->registry = $registry ?? new McpToolRegistry();
    }

    /**
     * The /.well-known/ard.json rewrite (run on init and before flushing).
     */
    public static function registerRewriteRules(): void
    {
        \add_rewrite_rule(self::WELL_KNOWN_PATTERN, 'index.php?' . self::WELL_KNOWN_VAR . '=1', 'top');
    }

    public function registerRoutes(): void
    {
        \register_rest_route(RestController::NAMESPACE_V1, '/ard.json', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'serveManifest'],
                'permission_callback' => '__return_true', // public discovery metadata
                'args' => [],
            ],
        ]);
        \register_rest_route(RestController::NAMESPACE_V1, '/openapi.json', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'serveOpenApi'],
                'permission_callback' => '__return_true', // public API description
                'args' => [],
            ],
        ]);
    }

    /**
     * Serve /.well-known/ard.json (template_redirect, early so canonical
     * redirects never see the request). The query var alone must not
     * trigger it on arbitrary URLs — the request path has to be the
     * well-known location.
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
        if (rtrim($path, '/') !== '/.well-known/ard.json') {
            return;
        }
        \header('Content-Type: application/json; charset=UTF-8');
        \header('Access-Control-Allow-Origin: *');
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static JSON manifest on a JSON endpoint.
        echo \wp_json_encode($this->manifest());
        exit;
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public function serveManifest(WP_REST_Request $request)
    {
        return new WP_REST_Response($this->manifest(), 200, ['Access-Control-Allow-Origin' => '*']);
    }

    /**
     * The plugin's OpenAPI document (generated from swagger.yaml; see
     * tools/check_swagger_sync.py).
     *
     * @return WP_REST_Response|WP_Error
     */
    public function serveOpenApi(WP_REST_Request $request)
    {
        $file = dirname(__DIR__) . '/' . self::OPENAPI_FILE;
        $doc = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($doc)) {
            return new WP_Error('openapi_unavailable', 'The OpenAPI document is not available.', ['status' => 404]);
        }
        return new WP_REST_Response($doc, 200, [
            'Access-Control-Allow-Origin' => '*',
            'Content-Type' => 'application/openapi+json',
        ]);
    }

    /**
     * @return array{entries: list<array<string, mixed>>}
     */
    public function manifest(): array
    {
        $toolNames = array_values(array_map(
            static fn (array $entry): string => (string) $entry['name'],
            $this->registry->entries()
        ));
        return ArdManifest::build(
            (string) \home_url(''),
            (string) \get_bloginfo('name'),
            $toolNames
        );
    }
}
