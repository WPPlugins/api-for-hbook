<?php
/**
 * Read-scope API key authentication (brief v2 §6).
 *
 * One hashed read key stored in wp_options, checked in REST permission
 * callbacks. Quote/book scopes are Phase 2 concerns; the scope vocabulary
 * is fixed now so keys do not need reissuing later.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class ApiKeyAuth
{
    public const SCOPE_READ = 'read';
    public const SCOPE_QUOTE = 'quote';
    public const SCOPE_BOOK = 'book';

    private const OPTION_NAME = 'hbook_ai_api_keys';

    /**
     * Create a key for the given scopes; returns the plaintext key once.
     *
     * A client label groups several keys (e.g. per-scope keys) under one
     * identity: quotes and idempotency keys are bound to the client, not to
     * individual keys (brief v2 §7.4 "keyed (client, key)"). Without a
     * label the key hash itself is the client id.
     *
     * @param list<string> $scopes
     * @throws \InvalidArgumentException on unknown scope or label
     */
    public function createKey(array $scopes = [self::SCOPE_READ], string $client = ''): string
    {
        $validScopes = [self::SCOPE_READ, self::SCOPE_QUOTE, self::SCOPE_BOOK];
        foreach ($scopes as $scope) {
            if (!in_array($scope, $validScopes, true)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation message; surfaced only in CLI contexts (WP-CLI key lifecycle, seed scripts), never HTML.
                throw new \InvalidArgumentException("unknown scope: {$scope}");
            }
        }
        if ($client !== '' && !preg_match('/^[A-Za-z0-9._-]{1,64}$/', $client)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation message; surfaced only in CLI contexts (WP-CLI key lifecycle, seed scripts), never HTML.
            throw new \InvalidArgumentException("invalid client label: {$client}");
        }
        $plaintext = 'hai_' . bin2hex(random_bytes(24));
        $keys = $this->loadKeys();
        $keys[] = [
            'hash' => $this->hash($plaintext),
            'scopes' => array_values(array_unique($scopes)),
            'client' => $client,
            'revoked' => 0,
            'created' => gmdate('c'),
        ];
        \update_option(self::OPTION_NAME, $keys, false);
        return $plaintext;
    }

    /**
     * Revoke a key by its plaintext value (brief v2 §10: keys must be
     * revocable). Returns false when the key is unknown.
     */
    public function revokeKey(string $plaintext): bool
    {
        $candidate = $this->hash($plaintext);
        $keys = $this->loadKeys();
        $revoked = false;
        foreach ($keys as $index => $entry) {
            if ((string) ($entry['hash'] ?? '') === $candidate) {
                $keys[$index]['revoked'] = 1;
                $revoked = true;
            }
        }
        if ($revoked) {
            \update_option(self::OPTION_NAME, $keys, false);
        }
        return $revoked;
    }

    /**
     * Validate an incoming key and resolve its client identity. The client
     * label (or the key hash when unlabeled) is the stable client id used to
     * bind quotes and idempotency keys (brief v2 §7.4, §8). Revoked keys
     * never resolve.
     *
     * @return array{id: string, scopes: list<string>}|null
     */
    public function identify(string $key): ?array
    {
        if ($key === '') {
            return null;
        }
        $candidate = $this->hash($key);
        foreach ($this->loadKeys() as $entry) {
            $stored = (string) ($entry['hash'] ?? '');
            if ($stored !== '' && hash_equals($stored, $candidate)) {
                if (!empty($entry['revoked'])) {
                    return null;
                }
                $client = (string) ($entry['client'] ?? '');
                return [
                    'id' => $client !== '' ? 'c:' . $client : $stored,
                    'scopes' => array_values((array) ($entry['scopes'] ?? [])),
                ];
            }
        }
        return null;
    }

    /**
     * Validate an incoming key against the store (constant-time compare).
     *
     * @param string $key plaintext key from the Authorization header
     * @param string $scope required scope
     */
    public function authorize(string $key, string $scope = self::SCOPE_READ): bool
    {
        $identity = $this->identify($key);
        return $identity !== null && in_array($scope, $identity['scopes'], true);
    }

    /**
     * Extract the key from an Authorization header value.
     */
    public function keyFromHeader(?string $header): string
    {
        if ($header === null) {
            return '';
        }
        if (preg_match('/^Bearer\s+(.+)$/i', trim($header), $matches)) {
            return trim($matches[1]);
        }
        return '';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadKeys(): array
    {
        $keys = \get_option(self::OPTION_NAME, []);
        return is_array($keys) ? array_values($keys) : [];
    }

    private function hash(string $plaintext): string
    {
        return hash('sha256', $plaintext);
    }
}
