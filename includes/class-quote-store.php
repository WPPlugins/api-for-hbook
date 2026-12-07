<?php
/**
 * Quote store: server-issued expiring quotes (brief v2 §8).
 *
 * A quote snapshots the price/availability computation and is bound to the
 * authenticated client. Lifecycle: open -> consumed (single use), hard expiry
 * (20 min default at the service layer). The stored snapshot is the drift
 * guard's baseline.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class QuoteStore
{
    private \wpdb $db;

    public function __construct(?\wpdb $db = null)
    {
        $this->db = $db ?? $GLOBALS['wpdb'];
    }

    /**
     * @param array<string, mixed> $request canonical stay request
     * @param array<string, mixed> $snapshot computed quote
     * @throws \RuntimeException when the quote cannot be stored
     */
    public function create(string $clientId, array $request, array $snapshot, int $ttlSeconds): string
    {
        $quoteId = 'qt_' . bin2hex(random_bytes(16));
        $inserted = $this->db->insert($this->table(), [
            'quote_id' => $quoteId,
            'client_id' => $clientId,
            'request' => (string) wp_json_encode($request),
            'snapshot' => (string) wp_json_encode($snapshot),
            'state' => 'open',
            'created_at' => (string) \current_time('mysql', 1),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + $ttlSeconds),
        ]);
        if ($inserted === false) {
            // Never hand out a quote id that is not stored (it would surface
            // as a confusing quote_not_found at commit time).
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal diagnostic; mapped to a generic REST internal error before any output.
            throw new \RuntimeException('quote store insert failed: ' . $this->db->last_error);
        }
        return $quoteId;
    }

    /**
     * @return array<string, mixed>|null {quote_id, client_id, request,
     *         snapshot, state, commit_key, created_at, expires_at}
     */
    public function get(string $quoteId): ?array
    {
        $row = $this->db->get_row($this->db->prepare(
            "SELECT * FROM {$this->table()} WHERE quote_id = %s",
            $quoteId
        ), ARRAY_A);
        if (!is_array($row)) {
            return null;
        }
        return [
            'quote_id' => (string) $row['quote_id'],
            'client_id' => (string) $row['client_id'],
            'request' => (array) json_decode((string) $row['request'], true),
            'snapshot' => (array) json_decode((string) $row['snapshot'], true),
            'state' => (string) $row['state'],
            'commit_key' => (string) ($row['commit_key'] ?? ''),
            'created_at' => (string) $row['created_at'],
            'expires_at' => (string) $row['expires_at'],
        ];
    }

    /**
     * Single-use commit, inside the booking critical section. The commit key
     * (the attempt nonce) records WHO consumed the quote so only that attempt
     * can reopen it after an unknown outcome; false when already consumed.
     */
    public function consume(string $quoteId, string $commitKey): bool
    {
        $this->db->query($this->db->prepare(
            "UPDATE {$this->table()} SET state = 'consumed', commit_key = %s
             WHERE quote_id = %s AND state = 'open'",
            $commitKey,
            $quoteId
        ));
        return (int) $this->db->rows_affected === 1;
    }

    /**
     * Give a consumed quote back to the market after the owning attempt
     * definitively created nothing (handler rejection, or an unknown outcome
     * that recovery resolved as "not created"). Only the consuming attempt
     * may reopen.
     */
    public function reopen(string $quoteId, string $commitKey): bool
    {
        $this->db->query($this->db->prepare(
            "UPDATE {$this->table()} SET state = 'open', commit_key = ''
             WHERE quote_id = %s AND state = 'consumed' AND commit_key = %s",
            $quoteId,
            $commitKey
        ));
        return (int) $this->db->rows_affected === 1;
    }

    public function purgeExpired(): int
    {
        $this->db->query($this->db->prepare(
            "DELETE FROM {$this->table()} WHERE expires_at < %s",
            \current_time('mysql', 1)
        ));
        return (int) $this->db->rows_affected;
    }

    private function table(): string
    {
        return $this->db->prefix . 'hbook_ai_quotes';
    }
}
