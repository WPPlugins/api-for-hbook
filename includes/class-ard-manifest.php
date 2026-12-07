<?php
/**
 * ARD manifest builder (Agentic Resource Discovery, /.well-known/ard.json).
 *
 * Pure PHP (WordPress-free). ARD publishers host a JSON manifest of
 * "entries", each a domain-anchored urn:air identifier plus an artifact
 * type (IANA media type), the artifact URL, capabilities and the
 * representative queries registries index semantically. This builds the
 * manifest for the site: the MCP server and the OpenAPI-described REST API.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class ArdManifest
{
    /**
     * @param string $baseUrl site base URL (e.g. https://example.com/shop)
     * @param string $siteName human-readable site/publisher name
     * @param list<string> $toolNames MCP tool names (capabilities tokens)
     * @return array{entries: list<array<string, mixed>>}
     */
    public static function build(string $baseUrl, string $siteName, array $toolNames): array
    {
        $base = rtrim($baseUrl, '/');
        $publisher = strtolower((string) wp_parse_url($base, PHP_URL_HOST));
        return [
            'entries' => [
                [
                    'identifier' => "urn:air:{$publisher}:hbook-ai/mcp",
                    'displayName' => "{$siteName} booking MCP server",
                    'type' => 'application/mcp-server-card+json',
                    'url' => $base . '/wp-json/hbook-ai/v1/mcp',
                    'capabilities' => array_values($toolNames),
                    'description' => 'AI-facing booking tools over HBook: availability, pricing, coupons, '
                        . 'quotes and quote-committed reservations.',
                    'representativeQueries' => [
                        'is the hotel available for two adults from March 3 to March 6',
                        'what would a three-night stay cost with breakfast',
                        'create a booking quote and reservation',
                        'what languages can I book in',
                    ],
                ],
                [
                    'identifier' => "urn:air:{$publisher}:hbook-ai/rest-api",
                    'displayName' => "{$siteName} booking REST API",
                    'type' => 'application/openapi+json',
                    'url' => $base . '/wp-json/hbook-ai/v1/openapi.json',
                    'description' => 'OpenAPI description of the AI-facing HBook booking REST API '
                        . '(availability, pricing, coupons, quotes, reservations).',
                    'representativeQueries' => [
                        'find the REST API documentation for the booking service',
                        'what endpoints does this booking API expose',
                        'how do I authenticate against the booking API',
                    ],
                ],
            ],
        ];
    }
}
