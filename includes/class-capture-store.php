<?php
/**
 * Capture store: authoritative record of API booking attempts
 * (brief v2 §7.4).
 *
 * A listener on HBook's own hb_create_reservation action appends every
 * insert made by the loopback adapter (id + resa_info + the attempt nonce).
 * When a loopback response is lost, this table provides the post-hoc answer
 * to "was the reservation created?", so a timed-out create is never blindly
 * retried. Only adapter-driven attempts are captured: website/admin bookings
 * live in HBook's resa table and can never match nonce-bound recovery
 * (docs/phase-2 §3).
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class CaptureStore
{
    private \wpdb $db;

    public function __construct(?\wpdb $db = null)
    {
        $this->db = $db ?? $GLOBALS['wpdb'];
    }

    /**
     * Hook HBook's reservation-insert action (run on every request; the hook
     * fires inside the admin-ajax sub-request, so capture rows are written
     * even when the sub-request's response is lost).
     */
    public function hookReservations(): void
    {
        \add_action('hb_create_reservation', function (array $resaInfo): void {
            $this->capture($resaInfo);
        }, 10, 1);
    }

    /**
     * Capture one insert — adapter-driven attempts only.
     *
     * The nonce rides along in the loopback form body (unknown keys are
     * ignored by the handler) and binds this row to the API attempt that
     * created the reservation. Website and admin bookings carry no nonce:
     * they are fully recorded in HBook's own resa table and can never be
     * adopted by nonce-bound recovery, so storing them here would be dead
     * data (deliberate narrowing of brief v2 §7.4's "every insert" — see
     * docs/phase-2 §3).
     *
     * @param array<string, mixed> $resaInfo exactly what HBook passes to
     *        do_action('hb_create_reservation', ...) (no row id)
     */
    public function capture(array $resaInfo): void
    {
        $nonce = sanitize_text_field(wp_unslash((string) ($_POST['hbook-ai-attempt-nonce'] ?? '')));
        if (!preg_match('/^[a-f0-9]{1,64}$/', $nonce)) {
            return;
        }
        $alphanum = (string) ($resaInfo['alphanum_id'] ?? '');
        $this->record($this->resolveResaId($alphanum), $alphanum, $resaInfo, $nonce);
    }

    public function record(int $resaId, string $alphanumId, array $resaInfo, string $attemptNonce = ''): void
    {
        $this->db->insert($this->table(), [
            'resa_id' => $resaId,
            'alphanum_id' => $alphanumId,
            'attempt_nonce' => $attemptNonce,
            'resa_info' => (string) wp_json_encode($resaInfo),
            'captured_at' => (string) \current_time('mysql', 1),
        ]);
    }

    /**
     * @return array<string, mixed>|null {id, resa_id, alphanum_id, resa_info}
     */
    public function findByAlphanum(string $alphanum): ?array
    {
        $row = $this->db->get_row($this->db->prepare(
            "SELECT * FROM {$this->table()} WHERE alphanum_id = %s ORDER BY id DESC LIMIT 1",
            $alphanum
        ), ARRAY_A);
        return $this->hydrate($row);
    }

    /**
     * Fingerprint search for unknown-outcome recovery (brief v2 §7.4):
     * a reservation matching (customer, accommodation, dates) created at or
     * after the given UTC timestamp. When an attempt nonce is given, only
     * captures written by that (client, idempotency key) pair match — a
     * foreign or website booking in the same window is never adopted.
     *
     * @return array<string, mixed>|null
     */
    public function findSince(
        string $capturedAfter,
        int $customerId,
        int $accomId,
        string $checkIn,
        string $checkOut,
        ?string $attemptNonce = null
    ): ?array {
        $rows = $this->db->get_results($this->db->prepare(
            "SELECT * FROM {$this->table()} WHERE captured_at >= %s ORDER BY id DESC",
            $capturedAfter
        ), ARRAY_A);
        foreach ((array) $rows as $row) {
            $entry = $this->hydrate($row);
            if ($entry === null) {
                continue;
            }
            if ($attemptNonce !== null && $entry['attempt_nonce'] !== $attemptNonce) {
                continue;
            }
            $info = $entry['resa_info'];
            if (
                (int) ($info['customer_id'] ?? 0) === $customerId
                && (int) ($info['accom_id'] ?? 0) === $accomId
                && (string) ($info['check_in'] ?? '') === $checkIn
                && (string) ($info['check_out'] ?? '') === $checkOut
            ) {
                return $entry;
            }
        }
        return null;
    }

    /**
     * The action payload carries no row id: resolve it from the unique
     * alphanum reference (or the request's insert_id as a fallback).
     */
    private function resolveResaId(string $alphanum): int
    {
        if ($alphanum !== '') {
            $id = $this->db->get_var($this->db->prepare(
                "SELECT id FROM {$this->db->prefix}hb_resa WHERE alphanum_id = %s",
                $alphanum
            ));
            if ($id !== null) {
                return (int) $id;
            }
        }
        return (int) $this->db->insert_id;
    }

    /**
     * @param mixed $row
     * @return array<string, mixed>|null
     */
    private function hydrate($row): ?array
    {
        if (!is_array($row)) {
            return null;
        }
        return [
            'id' => (int) $row['id'],
            'resa_id' => (int) $row['resa_id'],
            'alphanum_id' => (string) $row['alphanum_id'],
            'attempt_nonce' => (string) ($row['attempt_nonce'] ?? ''),
            'resa_info' => (array) json_decode((string) $row['resa_info'], true),
            'captured_at' => (string) $row['captured_at'],
        ];
    }

    private function table(): string
    {
        return $this->db->prefix . 'hbook_ai_captures';
    }
}
