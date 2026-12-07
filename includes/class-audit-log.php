<?php
/**
 * Integration audit log (brief v2 §7.3, §10).
 *
 * HBook's own resa logs are purged after two weeks and API bookings carry
 * `origin = website` in vendor rows; durable provenance (correlation id,
 * idempotency key, client, events) lives here. Payloads minimize personal
 * data — never full guest details.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class AuditLog
{
    private \wpdb $db;

    public function __construct(?\wpdb $db = null)
    {
        $this->db = $db ?? $GLOBALS['wpdb'];
    }

    /**
     * @param array<string, mixed> $payload minimal event context (totals,
     *        codes, drift fields) — no personal data
     */
    public function record(
        string $event,
        string $correlationId,
        string $clientId,
        int $resaId,
        string $idemKey,
        array $payload
    ): void {
        $this->db->insert($this->table(), [
            'correlation_id' => $correlationId,
            'client_id' => $clientId,
            // Clients may embed personal data in idempotency keys — store a
            // hash, never the plaintext (brief v2 §10).
            'idem_key' => $idemKey === '' ? '' : substr(hash('sha256', $idemKey), 0, 16),
            'event' => $event,
            'resa_id' => $resaId,
            'payload' => (string) wp_json_encode($payload),
            'created_at' => (string) \current_time('mysql', 1),
        ]);
    }

    /**
     * All events for one correlation id, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function find(string $correlationId): array
    {
        $rows = $this->db->get_results($this->db->prepare(
            "SELECT * FROM {$this->table()} WHERE correlation_id = %s ORDER BY id ASC",
            $correlationId
        ), ARRAY_A);
        $events = [];
        foreach ((array) $rows as $row) {
            $events[] = [
                'id' => (int) $row['id'],
                'event' => (string) $row['event'],
                'client_id' => (string) $row['client_id'],
                'idem_key' => (string) $row['idem_key'],
                'resa_id' => (int) $row['resa_id'],
                'payload' => (array) json_decode((string) $row['payload'], true),
                'created_at' => (string) $row['created_at'],
            ];
        }
        return $events;
    }

    private function table(): string
    {
        return $this->db->prefix . 'hbook_ai_audit';
    }
}
