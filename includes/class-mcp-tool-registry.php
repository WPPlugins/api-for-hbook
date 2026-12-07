<?php
/**
 * MCP tool catalogue: the REST API surface exposed over tools/list and the
 * mapping of tool calls onto REST requests (thin-layer dispatch).
 *
 * Pure PHP (WordPress-free). Input schemas are derived from the REST
 * argument schemas (the documentation-only arg schemas of the REST routes
 * are the single source of truth), and every tool names the REST route it
 * forwards to — auth, validation, rate limiting and the stable error
 * envelope stay in the REST layer.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class McpToolRegistry
{
    /**
     * @return list<array{
     *     name: string,
     *     description: string,
     *     scope: string|null, null = public tool (no scope required)
     *     method: string,
     *     route: string,
     *     path_params: list<string>,
     *     header_params: array<string, string>,
     *     properties: array<string, mixed>,
     *     required: list<string>
     * }>
     */
    public function entries(): array
    {
        return [
            [
                'name' => 'list_accommodations',
                'description' => 'List the bookable accommodation types (paginated). Text fields render '
                    . 'in the requested language; language_fallback marks untranslated entries.',
                'scope' => null, // public catalog (mirrors the public REST route)
                'method' => 'GET',
                'route' => '/hbook-ai/v1/accommodations',
                'path_params' => [],
                'header_params' => [],
                'properties' => array_merge(RestController::paginationArgs(), RestController::langArg()),
                'required' => [],
            ],
            [
                'name' => 'get_accommodation',
                'description' => 'Get one accommodation type with its configured extras (option and '
                    . 'choice ids needed to price and book extras).',
                'scope' => null, // public catalog (mirrors the public REST route)
                'method' => 'GET',
                'route' => '/hbook-ai/v1/accommodations/{id}',
                'path_params' => ['id'],
                'header_params' => [],
                'properties' => array_merge(RestController::accommodationIdArgs(), RestController::langArg()),
                'required' => ['id'],
            ],
            [
                'name' => 'check_availability',
                'description' => 'Check which accommodations are available for a stay.',
                'scope' => ApiKeyAuth::SCOPE_READ,
                'method' => 'POST',
                'route' => '/hbook-ai/v1/availability',
                'path_params' => [],
                'header_params' => [],
                'properties' => array_merge(RestController::stayArgs(), RestController::langArg()),
                'required' => ['check_in', 'check_out', 'adults', 'children'],
            ],
            [
                'name' => 'calculate_price',
                'description' => 'Compute the authoritative price for a stay, including extras and an '
                    . 'optional coupon. Call before create_quote.',
                'scope' => ApiKeyAuth::SCOPE_READ,
                'method' => 'POST',
                'route' => '/hbook-ai/v1/price',
                'path_params' => [],
                'header_params' => [],
                'properties' => RestController::priceArgs(),
                'required' => ['accommodation_id', 'check_in', 'check_out', 'adults', 'children'],
            ],
            [
                'name' => 'validate_coupon',
                'description' => 'Validate a coupon code for a specific stay before applying it to a '
                    . 'price or quote.',
                'scope' => ApiKeyAuth::SCOPE_READ,
                'method' => 'POST',
                'route' => '/hbook-ai/v1/coupons/validate',
                'path_params' => [],
                'header_params' => [],
                'properties' => RestController::couponArgs(),
                'required' => ['coupon_code', 'accommodation_id', 'check_in', 'check_out'],
            ],
            [
                'name' => 'get_languages',
                'description' => 'List the languages the API accepts in the lang parameter (slugs and '
                    . 'locales) and which one is the default.',
                'scope' => null, // public discovery (mirrors the public REST route)
                'method' => 'GET',
                'route' => '/hbook-ai/v1/languages',
                'path_params' => [],
                'header_params' => [],
                'properties' => [],
                'required' => [],
            ],
            [
                'name' => 'get_customer_fields',
                'description' => 'Discover the configured guest form fields (ids and choices) required '
                    . 'by create_reservation.',
                'scope' => null, // public discovery (mirrors the public REST route)
                'method' => 'GET',
                'route' => '/hbook-ai/v1/customer-fields',
                'path_params' => [],
                'header_params' => [],
                'properties' => [],
                'required' => [],
            ],
            [
                'name' => 'get_reservation',
                'description' => 'Read a reservation by its reference. Requires the one-time reservation '
                    . 'access token returned when it was created; references alone are never sufficient.',
                'scope' => ApiKeyAuth::SCOPE_READ,
                'method' => 'GET',
                'route' => '/hbook-ai/v1/reservations/{reference}',
                'path_params' => ['reference'],
                'header_params' => ['reservation_token' => 'x-reservation-token'],
                'properties' => array_merge(BookingController::referenceArgs(), [
                    'reservation_token' => [
                        'description' => 'One-time reservation access token returned by create_reservation.',
                        'type' => 'string',
                    ],
                ]),
                'required' => ['reference', 'reservation_token'],
            ],
            [
                'name' => 'create_quote',
                'description' => 'Create an expiring, single-use price quote bound to this client. '
                    . 'Present the quoted totals to the guest and obtain explicit approval before '
                    . 'create_reservation.',
                'scope' => ApiKeyAuth::SCOPE_QUOTE,
                'method' => 'POST',
                'route' => '/hbook-ai/v1/quotes',
                'path_params' => [],
                'header_params' => [],
                'properties' => BookingController::quoteArgs(),
                'required' => ['accommodation_id', 'check_in', 'check_out', 'adults', 'children'],
            ],
            [
                'name' => 'get_quote',
                'description' => 'Fetch a previously created quote by its id (qt_...).',
                'scope' => ApiKeyAuth::SCOPE_QUOTE,
                'method' => 'GET',
                'route' => '/hbook-ai/v1/quotes/{id}',
                'path_params' => ['id'],
                'header_params' => [],
                'properties' => BookingController::quoteIdArgs(),
                'required' => ['id'],
            ],
            [
                'name' => 'create_reservation',
                'description' => 'Commit an approved quote into a reservation. Idempotent via '
                    . 'idempotency_key; requires guest_approved true and guest details from '
                    . 'get_customer_fields.',
                'scope' => ApiKeyAuth::SCOPE_BOOK,
                'method' => 'POST',
                'route' => '/hbook-ai/v1/reservations',
                'path_params' => [],
                'header_params' => [],
                'properties' => BookingController::reservationArgs(),
                'required' => ['quote_id', 'idempotency_key', 'guest_approved', 'guest'],
            ],
        ];
    }

    /**
     * Tool definitions for tools/list, filtered to the scopes the API key
     * grants (the set may vary per authorization; MCP says so explicitly),
     * in stable declaration order.
     *
     * @param list<string> $scopes
     * @return list<array<string, mixed>>
     */
    public function tools(array $scopes): array
    {
        $tools = [];
        foreach ($this->entries() as $entry) {
            // Scope-less entries are public tools (they mirror public REST
            // routes) and are listed for every caller.
            if ($entry['scope'] !== null && !in_array($entry['scope'], $scopes, true)) {
                continue;
            }
            $schema = [
                'type' => 'object',
                'properties' => $entry['properties'],
                'required' => $entry['required'],
                'additionalProperties' => false,
            ];
            if ($entry['properties'] === []) {
                // Parameterless tools accept only empty objects (MCP guidance).
                $schema = ['type' => 'object', 'additionalProperties' => false];
            }
            $tools[] = [
                'name' => $entry['name'],
                'description' => $entry['description'],
                'inputSchema' => $schema,
            ];
        }
        return $tools;
    }

    /**
     * The catalogue entry for a tool name, or null when unknown.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $name): ?array
    {
        foreach ($this->entries() as $entry) {
            if ($entry['name'] === $name) {
                return $entry;
            }
        }
        return null;
    }

    /**
     * Map a tool call onto its REST request. Path parameters are
     * interpolated into the URL, designated parameters become HTTP headers,
     * the rest become request parameters. Null when the tool is unknown or
     * a path parameter is missing/not scalar.
     *
     * @param array<string, mixed> $arguments
     * @return array{method: string, url: string, params: array<string, mixed>, headers: array<string, string>}|null
     */
    public function requestFor(string $name, array $arguments): ?array
    {
        $entry = $this->find($name);
        if ($entry === null) {
            return null;
        }
        $url = (string) $entry['route'];
        $params = $arguments;
        foreach ((array) $entry['path_params'] as $key) {
            $value = self::normalizeScalar($arguments[$key] ?? null);
            if ($value === false) {
                return null;
            }
            $url = str_replace('{' . $key . '}', rawurlencode((string) $value), $url);
            unset($params[$key]);
        }
        $headers = [];
        foreach ((array) $entry['header_params'] as $key => $header) {
            $raw = $arguments[$key] ?? null;
            if ($raw !== null) {
                // Header values travel verbatim into WP_REST_Request; refuse
                // anything but printable text (no CRLF/NUL smuggling).
                $value = self::normalizeScalar($raw);
                if ($value === false || preg_match('/[\x00-\x1F\x7F]/', (string) $value)) {
                    return null;
                }
                $headers[(string) $header] = (string) $value;
            }
            unset($params[$key]);
        }
        return [
            'method' => (string) $entry['method'],
            'url' => $url,
            'params' => $params,
            'headers' => $headers,
        ];
    }

    /**
     * Path/header parameters must be strings or integers; whole floats from
     * JSON (42.0) normalize to ints, booleans and fractions are never valid
     * identifiers. False when the value cannot be a parameter.
     *
     * @param mixed $value
     * @return int|string|false
     */
    private static function normalizeScalar($value)
    {
        if (is_int($value) || is_string($value)) {
            return $value;
        }
        if (is_float($value) && floor($value) === $value) {
            return (int) $value;
        }
        return false;
    }
}
