<?php
/**
 * MCP protocol core for the 2026-07-28 stateless revision: server/discover,
 * tools/list and tools/call plus the per-request validation the revision
 * mandates (protocol version in _meta and headers, request metadata
 * headers).
 *
 * Pure PHP (WordPress-free). Tool execution is delegated to an injected
 * executor callable — in the plugin that closure forwards onto the REST
 * routes, so auth, validation, rate limiting and the stable error envelope
 * stay in the REST layer.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class McpProtocol
{
    /** The only protocol revision this server implements. */
    public const PROTOCOL_VERSION = '2026-07-28';

    public const SERVER_NAME = 'api-for-hbook';
    public const SERVER_VERSION = '0.8.0';

    // MCP-allocated JSON-RPC error codes (2026-07-28 error-code policy).
    public const HEADER_MISMATCH = -32020;
    public const MISSING_CLIENT_CAPABILITY = -32021;
    public const UNSUPPORTED_PROTOCOL_VERSION = -32022;

    private McpToolRegistry $registry;

    /** @var callable(string, array<string, mixed>): array<string, mixed> */
    private $executor;

    /**
     * @param callable(string, array<string, mixed>): array<string, mixed> $executor
     *     returns ['ok' => true, 'data' => mixed] or
     *     ['ok' => false, 'code' => string, 'message' => string,
     *      'status' => int, 'details' => list<string>]
     */
    public function __construct(McpToolRegistry $registry, callable $executor)
    {
        $this->registry = $registry;
        $this->executor = $executor;
    }

    /**
     * Handle one raw JSON-RPC message body.
     *
     * @param array<string, string> $headers lowercased header name => value
     * @param list<string> $scopes scopes the API key grants
     * @return array{http: int, body: array<string, mixed>|null} HTTP status
     *     and JSON-RPC body (null body for accepted notifications)
     */
    public function handle(string $raw, array $headers, array $scopes = []): array
    {
        $message = JsonRpc::parse(JsonRpc::decode($raw));
        if ($message['type'] === 'invalid') {
            $error = (array) $message['error'];
            return [
                'http' => 400,
                'body' => JsonRpc::error($message['id'], (int) $error['code'], (string) $error['message']),
            ];
        }
        if ($message['type'] === 'notification') {
            // Header requirements for notification POSTs are undefined in
            // this revision; accept well-formed ones without a body. A
            // notification must never carry side effects, so a tool call
            // without an id is rejected rather than silently dropped.
            if ($message['method'] === 'tools/call') {
                return $this->failure(
                    null,
                    JsonRpc::INVALID_REQUEST,
                    'tools/call requires a request id; notifications must not have side effects.',
                    400
                );
            }
            return ['http' => 202, 'body' => null];
        }

        $method = (string) $message['method'];
        if ($method === 'initialize') {
            // A modern-only server should name its versions on initialize.
            return $this->failure(
                $message['id'],
                JsonRpc::METHOD_NOT_FOUND,
                'Method not found: this server implements the stateless MCP ' . self::PROTOCOL_VERSION
                . ' revision (no initialize handshake).',
                404,
                ['supported' => [self::PROTOCOL_VERSION]]
            );
        }

        $mismatch = $this->validateHeaders($message, $headers);
        if ($mismatch !== null) {
            return $mismatch;
        }
        $invalid = $this->validateMeta($message);
        if ($invalid !== null) {
            return $invalid;
        }
        $mismatch = $this->matchHeaders($message, $headers);
        if ($mismatch !== null) {
            return $mismatch;
        }

        $params = $message['params'];
        $version = (string) ($params->_meta->{'io.modelcontextprotocol/protocolVersion'} ?? '');
        if ($version !== self::PROTOCOL_VERSION) {
            return $this->failure(
                $message['id'],
                self::UNSUPPORTED_PROTOCOL_VERSION,
                'Unsupported protocol version.',
                400,
                ['supported' => [self::PROTOCOL_VERSION], 'requested' => $version]
            );
        }

        switch ($method) {
            case 'server/discover':
                return ['http' => 200, 'body' => JsonRpc::response($message['id'], $this->discoverResult())];
            case 'tools/list':
                return ['http' => 200, 'body' => JsonRpc::response($message['id'], $this->listResult($scopes))];
            case 'tools/call':
                return $this->callTool($message, $scopes);
            default:
                return $this->failure(
                    $message['id'],
                    JsonRpc::METHOD_NOT_FOUND,
                    "Method not found: {$method}.",
                    404,
                    ['supported' => [self::PROTOCOL_VERSION]]
                );
        }
    }

    // ------------------------------------------------------------------
    // Per-request validation (2026-07-28 "Server Validation")
    // ------------------------------------------------------------------

    /**
     * Required standard headers must be present before anything else, so
     * legacy clients get a recognized modern error and never a silent fall
     * back.
     *
     * @param array<string, string> $headers
     * @return array{http: int, body: array<string, mixed>|null}|null
     */
    private function validateHeaders(array $message, array $headers): ?array
    {
        $required = ['mcp-protocol-version', 'mcp-method'];
        if ($message['method'] === 'tools/call') {
            $required[] = 'mcp-name';
        }
        foreach ($required as $header) {
            if (trim((string) ($headers[$header] ?? '')) === '') {
                return $this->headerMismatch($message['id'], "Missing required header: {$header}.");
            }
        }
        return null;
    }

    /**
     * Required _meta fields on every request (base protocol).
     *
     * @return array{http: int, body: array<string, mixed>|null}|null
     */
    private function validateMeta(array $message): ?array
    {
        $params = $message['params'];
        $meta = $params !== null ? ($params->_meta ?? null) : null;
        if (!($meta instanceof \stdClass)) {
            return $this->invalidParams($message['id'], 'Missing params._meta.');
        }
        $version = $meta->{'io.modelcontextprotocol/protocolVersion'} ?? null;
        if (!is_string($version) || $version === '') {
            return $this->invalidParams($message['id'], 'Missing _meta io.modelcontextprotocol/protocolVersion.');
        }
        $capabilities = $meta->{'io.modelcontextprotocol/clientCapabilities'} ?? null;
        if (!($capabilities instanceof \stdClass)) {
            return $this->invalidParams($message['id'], 'Missing _meta io.modelcontextprotocol/clientCapabilities.');
        }
        return null;
    }

    /**
     * Headers mirror body fields and must agree with them (anti-spoofing).
     *
     * @param array<string, string> $headers
     * @return array{http: int, body: array<string, mixed>|null}|null
     */
    private function matchHeaders(array $message, array $headers): ?array
    {
        $params = $message['params'];
        $version = (string) ($params->_meta->{'io.modelcontextprotocol/protocolVersion'} ?? '');
        if (trim((string) $headers['mcp-protocol-version']) !== $version) {
            return $this->headerMismatch(
                $message['id'],
                'Header mismatch: MCP-Protocol-Version does not match the body _meta value.'
            );
        }
        if (trim((string) $headers['mcp-method']) !== $message['method']) {
            return $this->headerMismatch(
                $message['id'],
                'Header mismatch: Mcp-Method does not match the body method.'
            );
        }
        if ($message['method'] === 'tools/call') {
            $name = $params->name ?? null;
            $headerName = JsonRpc::decodeHeaderValue(trim((string) $headers['mcp-name']));
            if (!is_string($name) || $headerName !== $name) {
                return $this->headerMismatch(
                    $message['id'],
                    'Header mismatch: Mcp-Name does not match the body params.name.'
                );
            }
        }
        return null;
    }

    // ------------------------------------------------------------------
    // Results
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function discoverResult(): array
    {
        return [
            'resultType' => 'complete',
            'supportedVersions' => [self::PROTOCOL_VERSION],
            'capabilities' => ['tools' => (object) []],
            '_meta' => self::serverInfo(),
            'instructions' => 'AI-facing booking API for HBook. Flow: check_availability -> calculate_price '
                . '-> create_quote -> present the quoted totals to the guest and obtain explicit approval '
                . '-> create_reservation. Quotes are single-use and expire quickly; quote ids (qt_...) are '
                . 'carried forward unchanged. Use get_languages for the lang parameter, get_customer_fields '
                . 'for guest fields. Errors carry stable codes (validation_failed with data.details, '
                . 'unsupported_language, rule_violation, ...).',
            'ttlMs' => 3600000,
            'cacheScope' => 'private',
        ];
    }

    /**
     * @param list<string> $scopes
     * @return array<string, mixed>
     */
    private function listResult(array $scopes): array
    {
        return [
            'resultType' => 'complete',
            'tools' => $this->registry->tools($scopes),
            '_meta' => self::serverInfo(),
            'ttlMs' => 300000,
            'cacheScope' => 'private',
        ];
    }

    /**
     * @param array<string, mixed> $message parsed request
     * @param list<string> $scopes
     * @return array{http: int, body: array<string, mixed>|null}
     */
    private function callTool(array $message, array $scopes): array
    {
        $params = $message['params'];
        $name = $params->name ?? null;
        if (!is_string($name) || $name === '') {
            return $this->invalidParams($message['id'], 'Missing params.name.');
        }
        $rawArguments = $params->arguments ?? null;
        if ($rawArguments !== null && !($rawArguments instanceof \stdClass)) {
            return $this->invalidParams($message['id'], 'params.arguments must be an object.');
        }

        $entry = $this->registry->find($name);
        $needsScope = $entry !== null && $entry['scope'] !== null;
        if ($entry === null || ($needsScope && !in_array($entry['scope'], $scopes, true))) {
            // Scope-hidden tools are simply unknown to this caller.
            return $this->failure(
                $message['id'],
                JsonRpc::INVALID_PARAMS,
                "Unknown tool: {$name}",
                400
            );
        }

        $arguments = $rawArguments === null ? [] : (array) JsonRpc::toArray($rawArguments);
        $outcome = ($this->executor)($name, $arguments);
        if (!empty($outcome['ok'])) {
            $data = $outcome['data'] ?? null;
            return ['http' => 200, 'body' => JsonRpc::response($message['id'], [
                'resultType' => 'complete',
                'content' => [['type' => 'text', 'text' => (string) json_encode($data)]],
                'structuredContent' => $data,
                'isError' => false,
                '_meta' => self::serverInfo(),
            ])];
        }

        // Rich payloads ride along in data — never over the envelope keys.
        $extra = array_diff_key(
            (array) ($outcome['extra'] ?? []),
            ['status' => true, 'details' => true]
        );
        $envelope = [
            'code' => (string) ($outcome['code'] ?? 'internal_error'),
            'message' => (string) ($outcome['message'] ?? 'Internal error.'),
            'data' => array_merge(
                [
                    'status' => (int) ($outcome['status'] ?? 500),
                    'details' => array_values((array) ($outcome['details'] ?? [])),
                ],
                $extra
            ),
        ];
        return ['http' => 200, 'body' => JsonRpc::response($message['id'], [
            'resultType' => 'complete',
            'content' => [['type' => 'text', 'text' => (string) json_encode($envelope)]],
            'structuredContent' => $envelope,
            'isError' => true,
            '_meta' => self::serverInfo(),
        ])];
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private static function serverInfo(): array
    {
        return [
            'io.modelcontextprotocol/serverInfo' => [
                'name' => self::SERVER_NAME,
                'version' => self::SERVER_VERSION,
            ],
        ];
    }

    /**
     * @param mixed $data
     * @return array{http: int, body: array<string, mixed>}
     */
    private function failure(int|string|null $id, int $code, string $message, int $status, $data = null): array
    {
        return ['http' => $status, 'body' => JsonRpc::error($id, $code, $message, $data)];
    }

    /**
     * @return array{http: int, body: array<string, mixed>}
     */
    private function headerMismatch(int|string|null $id, string $message): array
    {
        return $this->failure($id, self::HEADER_MISMATCH, $message, 400);
    }

    /**
     * @return array{http: int, body: array<string, mixed>}
     */
    private function invalidParams(int|string|null $id, string $message): array
    {
        return $this->failure($id, JsonRpc::INVALID_PARAMS, $message, 400);
    }
}
