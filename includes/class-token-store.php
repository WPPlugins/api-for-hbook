<?php
/**
 * Reservation access tokens (brief v2 §10).
 *
 * POST /reservations returns a one-time high-entropy token, stored hashed and
 * scoped to one reservation. GET /reservations/{reference} requires it; the
 * alphanum reference alone is never sufficient (it is not an authenticator).
 * Tokens are read-only and revocable; re-issuing for a reservation replaces
 * the previous token.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class TokenStore
{
    private \wpdb $db;

    public function __construct(?\wpdb $db = null)
    {
        $this->db = $db ?? $GLOBALS['wpdb'];
    }

    /**
     * Issue (or re-issue) the token for a reservation; returns the plaintext
     * token once — only its hash is stored.
     */
    public function issue(int $resaId, string $reference): string
    {
        $plaintext = 'rv_' . bin2hex(random_bytes(32));
        $this->db->replace($this->table(), [
            'resa_id' => $resaId,
            'reference' => $reference,
            'token_hash' => $this->hash($plaintext),
            'revoked' => 0,
            'created_at' => (string) \current_time('mysql', 1),
        ]);
        return $plaintext;
    }

    /**
     * Constant-time verification; returns the token row (revoked included)
     * or null when the token does not match the reference.
     *
     * @return array<string, mixed>|null {resa_id, reference, revoked}
     */
    public function verify(string $reference, string $plaintext): ?array
    {
        if ($reference === '' || $plaintext === '') {
            return null;
        }
        $rows = $this->db->get_results($this->db->prepare(
            "SELECT * FROM {$this->table()} WHERE reference = %s",
            $reference
        ), ARRAY_A);
        $candidate = $this->hash($plaintext);
        foreach ((array) $rows as $row) {
            if (hash_equals((string) $row['token_hash'], $candidate)) {
                return [
                    'resa_id' => (int) $row['resa_id'],
                    'reference' => (string) $row['reference'],
                    'revoked' => (int) $row['revoked'],
                ];
            }
        }
        return null;
    }

    public function revoke(int $resaId): void
    {
        $this->db->update($this->table(), ['revoked' => 1], ['resa_id' => $resaId]);
    }

    private function hash(string $plaintext): string
    {
        return hash('sha256', $plaintext);
    }

    private function table(): string
    {
        return $this->db->prefix . 'hbook_ai_tokens';
    }
}
