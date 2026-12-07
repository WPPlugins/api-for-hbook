<?php
/**
 * REST controller: the MCP endpoint (POST /hbook-ai/v1/mcp) — streamable
 * HTTP transport for the stateless MCP 2026-07-28 revision.
 *
 * Thin layer (Phase 3): JSON-RPC framing and transport guards live here,
 * tool calls dispatch onto the existing REST routes via rest_do_request so
 * API-key auth, scopes, rate limiting, validation and the stable error
 * envelope all stay in the REST layer. Stateless by design — one message
 * per POST, plain application/json responses (no SSE), no sessions; per
 * the revision's guidance for older clients, GET/DELETE return 405 and
 * Mcp-Session-Id / Last-Event-ID headers are ignored.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class McpController
{
    public const ROUTE = '/mcp';

    /** Request body ceiling (JSON-RPC messages are small). */
    public const MAX_BODY_BYTES = 65536;

    private ApiKeyAuth $auth;
    private RequestGuard $guard;

    public function __construct(ApiKeyAuth $auth, RequestGuard $guard)
    {
        $this->auth = $auth;
        $this->guard = $guard;
    }

    public function registerRoutes(): void
    {
        \register_rest_route(RestController::NAMESPACE_V1, self::ROUTE, [
            [
                'methods' => 'POST',
                'callback' => [$this, 'handle'],
                'permission_callback' => [$this, 'requireKey'],
                'args' => [],
            ],
        ]);
        // Legacy probe paths: this revision has no GET stream and no
        // session termination (405 keeps old clients from guessing).
        foreach (['GET', 'DELETE'] as $method) {
            \register_rest_route(RestController::NAMESPACE_V1, self::ROUTE, [
                [
                    'methods' => $method,
                    'callback' => [$this, 'methodNotAllowed'],
                    'permission_callback' => [$this, 'requireKey'],
                    'args' => [],
                ],
            ]);
        }

        // Accepted notifications go out as 202 with no body at all; the
        // REST server would otherwise serialize the null payload.
        \add_filter('rest_pre_serve_request', function (bool $served, $result, $request): bool {
            if (
                !$served
                && $result instanceof WP_REST_Response
                && $result->get_status() === 202
                && $result->get_data() === null
                && $request->get_route() === '/' . RestController::NAMESPACE_V1 . self::ROUTE
            ) {
                return true; // echo nothing
            }
            return $served;
        }, 10, 3);
    }

    /**
     * Any valid key opens the endpoint; per-tool scopes are enforced by the
     * REST routes each tool call dispatches to (and in tools/list).
     */
    public function requireKey(WP_REST_Request $request): bool|WP_Error
    {
        // Body cap before any rate budget is charged on it.
        if (strlen((string) $request->get_body()) > self::MAX_BODY_BYTES) {
            return new WP_Error('mcp_payload_too_large', 'Request body too large.', ['status' => 413]);
        }
        return $this->guard->authorizeAny($request);
    }

    /**
     * @return WP_Error
     */
    public function methodNotAllowed(WP_REST_Request $request)
    {
        return new WP_Error(
            'mcp_method_not_allowed',
            'The MCP endpoint accepts POST only; this server offers no server-initiated streams.',
            ['status' => 405]
        );
    }

    /**
     * @return WP_REST_Response|WP_Error
     */
    public function handle(WP_REST_Request $request)
    {
        $body = (string) $request->get_body();
        $originError = $this->validateOrigin((string) $request->get_header('origin'));
        if ($originError !== null) {
            return $originError;
        }
        $acceptError = $this->validateAccept((string) $request->get_header('accept'));
        if ($acceptError !== null) {
            return $acceptError;
        }

        $response = (new McpProtocol(new McpToolRegistry(), $this->executor($request)))->handle(
            $body,
            [
                'mcp-protocol-version' => (string) $request->get_header('mcp-protocol-version'),
                'mcp-method' => (string) $request->get_header('mcp-method'),
                'mcp-name' => (string) $request->get_header('mcp-name'),
            ],
            $this->scopes($request)
        );
        return new WP_REST_Response($response['body'], $response['http']);
    }

    // ------------------------------------------------------------------
    // Transport guards (streamable HTTP security requirements)
    // ------------------------------------------------------------------

    /**
     * DNS-rebinding protection: a browser Origin must be the site's own.
     * Non-browser clients send none and pass.
     */
    private function validateOrigin(string $origin): ?WP_Error
    {
        if (trim($origin) === '') {
            return null;
        }
        $home = wp_parse_url((string) \home_url('/'));
        $sent = wp_parse_url($origin);
        $homePort = (int) ($home['port'] ?? (strtolower((string) ($home['scheme'] ?? '')) === 'https' ? 443 : 80));
        $sentPort = (int) ($sent['port'] ?? (strtolower((string) ($sent['scheme'] ?? '')) === 'https' ? 443 : 80));
        // Full origin tuple (scheme, host, port) — RFC 6454.
        $valid = is_array($sent)
            && isset($sent['host'])
            && in_array(strtolower((string) ($sent['scheme'] ?? '')), ['http', 'https'], true)
            && strtolower((string) ($sent['scheme'] ?? '')) === strtolower((string) ($home['scheme'] ?? ''))
            && strtolower((string) $sent['host']) === strtolower((string) ($home['host'] ?? ''))
            && $sentPort === $homePort;
        if (!$valid) {
            return new WP_Error('mcp_invalid_origin', 'Invalid Origin header.', ['status' => 403]);
        }
        return null;
    }

    /**
     * Clients must accept both response content types the transport may
     * use (this server answers with application/json).
     */
    private function validateAccept(string $accept): ?WP_Error
    {
        $types = [];
        foreach (explode(',', $accept) as $part) {
            $type = strtolower(trim((string) strstr($part, ';', true) ?: $part));
            if ($type !== '') {
                $types[] = $type;
            }
        }
        if (!in_array('application/json', $types, true) || !in_array('text/event-stream', $types, true)) {
            return new WP_Error(
                'mcp_not_acceptable',
                'Accept must list both application/json and text/event-stream.',
                ['status' => 406]
            );
        }
        return null;
    }

    // ------------------------------------------------------------------
    // Dispatch
    // ------------------------------------------------------------------

    /**
     * Tool executor: map the call onto its REST route and let the REST
     * layer do what it already does. The stable error envelope survives
     * intact — rich payloads ride along in data. Rate limiting is charged
     * by the REST layer on both ends (the 'mcp' budget here, the target
     * route's scope budget inside).
     *
     * @return callable(string, array<string, mixed>): array<string, mixed>
     */
    private function executor(WP_REST_Request $outer): callable
    {
        return function (string $tool, array $arguments) use ($outer): array {
            $mapping = (new McpToolRegistry())->requestFor($tool, $arguments);
            if ($mapping === null) {
                return [
                    'ok' => false,
                    'code' => 'validation_failed',
                    'message' => 'Missing or invalid path parameter for this tool.',
                    'status' => 400,
                    'details' => ['missing_required_parameter'],
                ];
            }
            $inner = new WP_REST_Request($mapping['method'], $mapping['url']);
            foreach ($mapping['params'] as $name => $value) {
                $inner->set_param($name, $value);
            }
            foreach ($mapping['headers'] as $name => $value) {
                $inner->set_header($name, $value);
            }
            $inner->set_header('authorization', (string) $outer->get_header('authorization'));

            $response = \rest_do_request($inner);
            if ($response instanceof WP_Error) {
                $data = (array) $response->get_error_data();
                $extra = $data;
                unset($extra['status'], $extra['details']);
                return [
                    'ok' => false,
                    'code' => (string) $response->get_error_code(),
                    'message' => (string) $response->get_error_message(),
                    'status' => (int) ($data['status'] ?? 500),
                    'details' => array_values((array) ($data['details'] ?? [])),
                    'extra' => $extra,
                ];
            }
            // The REST server converts WP_Error handlers to error responses
            // before dispatch returns: map those back onto tool errors.
            $data = (array) $response->get_data();
            if ($response->get_status() >= 400 && isset($data['code'])) {
                $errorData = (array) ($data['data'] ?? []);
                $extra = $errorData;
                unset($extra['status'], $extra['details']);
                return [
                    'ok' => false,
                    'code' => (string) $data['code'],
                    'message' => (string) ($data['message'] ?? ''),
                    'status' => $response->get_status(),
                    'details' => array_values((array) ($errorData['details'] ?? [])),
                    'extra' => $extra,
                ];
            }
            return ['ok' => true, 'data' => $response->get_data()];
        };
    }

    /**
     * Scopes the presented key grants (tools/list visibility).
     *
     * @return list<string>
     */
    private function scopes(WP_REST_Request $request): array
    {
        $key = $this->auth->keyFromHeader($request->get_header('authorization'));
        $identity = $this->auth->identify($key);
        return $identity !== null ? array_values((array) $identity['scopes']) : [];
    }
}
