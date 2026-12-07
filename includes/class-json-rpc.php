<?php
/**
 * JSON-RPC 2.0 message layer for the MCP endpoint.
 *
 * Pure PHP (WordPress-free). MCP 2026-07-28 carries a single JSON-RPC
 * message per HTTP POST (batching is gone), request ids are strings or
 * integers and never null, and error codes follow the MCP allocation:
 * -32700/-32600..-32603 plus the protocol's -32020..-32022.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class JsonRpc
{
    public const PARSE_ERROR = -32700;
    public const INVALID_REQUEST = -32600;
    public const METHOD_NOT_FOUND = -32601;
    public const INVALID_PARAMS = -32602;
    public const INTERNAL_ERROR = -32603;

    /** Nesting cap for incoming JSON (depth bombs stay cheap to reject). */
    public const MAX_DEPTH = 32;

    /**
     * Decode a raw JSON-RPC message body. Returns the decoded value (an
     * object for well-formed messages) or null on malformed JSON; the
     * ambient json_last_error() distinguishes the two in parse(). Always
     * decodes — even empty input — so the error state is deterministic.
     */
    public static function decode(string $raw)
    {
        return json_decode($raw, false, self::MAX_DEPTH);
    }

    /**
     * Normalize a decoded message.
     *
     * @param mixed $decoded JsonRpc::decode() output
     * @return array{
     *     type: 'request'|'notification'|'invalid',
     *     id: int|string|null,
     *     method: string,
     *     params: \stdClass|null,
     *     error: array{code: int, message: string}|null
     * }
     */
    public static function parse($decoded): array
    {
        $invalid = static fn (string $message, $id = null): array => [
            'type' => 'invalid',
            'id' => is_int($id) || is_string($id) ? $id : null,
            'method' => '',
            'params' => null,
            'error' => ['code' => self::INVALID_REQUEST, 'message' => $message],
        ];

        if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
            return [
                'type' => 'invalid',
                'id' => null,
                'method' => '',
                'params' => null,
                'error' => ['code' => self::PARSE_ERROR, 'message' => 'Parse error.'],
            ];
        }
        if (!($decoded instanceof \stdClass)) {
            if (is_array($decoded)) {
                return $invalid('Invalid request: batched JSON-RPC messages are not supported; send one message per request.');
            }
            return $invalid('Invalid request.');
        }
        if (($decoded->jsonrpc ?? null) !== '2.0') {
            return $invalid('Invalid request: jsonrpc must be "2.0".', $decoded->id ?? null);
        }
        $method = $decoded->method ?? null;
        if (!is_string($method) || $method === '') {
            return $invalid('Invalid request: method must be a non-empty string.', $decoded->id ?? null);
        }
        $params = $decoded->params ?? null;
        if (property_exists($decoded, 'params') && !($params instanceof \stdClass)) {
            return $invalid('Invalid request: params must be an object.', $decoded->id ?? null);
        }
        if (!property_exists($decoded, 'id')) {
            return ['type' => 'notification', 'id' => null, 'method' => $method, 'params' => $params, 'error' => null];
        }
        if (!is_int($decoded->id) && !is_string($decoded->id)) {
            return $invalid('Invalid request: id must be a string or integer.', null);
        }
        return ['type' => 'request', 'id' => $decoded->id, 'method' => $method, 'params' => $params, 'error' => null];
    }

    /**
     * @param array<string, mixed> $result
     * @return array{jsonrpc: string, id: int|string, result: array<string, mixed>}
     */
    public static function response(int|string $id, array $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * @param mixed $data extra error data (omitted when null)
     * @return array<string, mixed>
     */
    public static function error(int|string|null $id, int $code, string $message, $data = null): array
    {
        $error = ['code' => $code, 'message' => $message];
        if ($data !== null) {
            $error['data'] = $data;
        }
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => $error];
    }

    /**
     * Deep-convert a decoded JSON value to PHP arrays (stdClass leaves
     * become associative arrays).
     *
     * @param mixed $value
     * @return mixed
     */
    public static function toArray($value)
    {
        if ($value instanceof \stdClass) {
            $out = [];
            foreach (get_object_vars($value) as $key => $item) {
                $out[$key] = self::toArray($item);
            }
            return $out;
        }
        if (is_array($value)) {
            return array_map([self::class, 'toArray'], $value);
        }
        return $value;
    }

    /**
     * Decode an Mcp-Name / Mcp-Param-* header value: plain ASCII passes
     * through, the =?base64?...?= sentinel is decoded. Broken sentinel
     * payloads decode to '' (they can never match a body value).
     */
    public static function decodeHeaderValue(string $header): string
    {
        if (!str_starts_with($header, '=?base64?') || !str_ends_with($header, '?=')) {
            return $header;
        }
        $decoded = base64_decode(substr($header, 9, -2), true);
        return $decoded === false ? '' : $decoded;
    }
}
