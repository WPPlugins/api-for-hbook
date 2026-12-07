<?php
/**
 * Idempotency store for POST /reservations (brief v2 §7.4).
 *
 * State machine keyed (client, idem_key):
 *   in_flight  attempt claimed; a crash leaves the outcome unknown
 *   unknown    transport failure/timeout: recovery (capture scan) required
 *   done       a reservation was created; response recorded for replay
 *   failed     terminal failure without a reservation; response recorded
 *
 * Ownership rules (exactly-once under concurrency):
 *   - claim() is atomic: INSERT for fresh keys, compare-and-swap UPDATE on
 *     the observed updated_at for stale in_flight/unknown takeovers; only
 *     one caller can own an attempt at a time;
 *   - mark()/release() are state-guarded: they only affect rows still owned
 *     (state='in_flight'), so a losing caller can never destroy a recorded
 *     outcome;
 *   - get()/claim() ignore rows past their TTL.
 *
 * Replays return the recorded response; a different payload for the same key
 * is a conflict (the service compares fingerprints). Rows are authoritative
 * and carry a TTL (24 h at the service layer) — never HBook rows. Recorded
 * responses are encrypted at rest (they contain one-time access tokens).
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class IdempotencyStore
{
    public const STATE_IN_FLIGHT = 'in_flight';
    public const STATE_UNKNOWN = 'unknown';
    public const STATE_DONE = 'done';
    public const STATE_FAILED = 'failed';

    /** An in_flight row untouched this long is considered crashed. */
    public const STALE_SECONDS = 120;

    private \wpdb $db;

    public function __construct(?\wpdb $db = null)
    {
        $this->db = $db ?? $GLOBALS['wpdb'];
    }

    /**
     * Canonical fingerprint of a request payload (key-order independent).
     *
     * @param array<string, mixed> $payload
     */
    public static function fingerprint(array $payload): string
    {
        $canonical = self::canonicalize($payload);
        return hash('sha256', (string) json_encode($canonical, JSON_UNESCAPED_SLASHES));
    }

    /**
     * Claim an attempt atomically.
     *
     *   claimed=true   the caller owns the attempt: existing=null for a
     *                  fresh key, or the pre-takeover row for a stale
     *                  in_flight / unknown row (outcome needs recovery).
     *   claimed=false  someone else owns it (or a terminal row exists):
     *                  existing carries its state so the caller can replay,
     *                  conflict-check or report in-progress.
     *
     * @return array{claimed: bool, existing: array<string, mixed>|null}
     */
    public function claim(string $clientId, string $key, string $fingerprint, int $ttlSeconds): array
    {
        $existing = $this->get($clientId, $key);
        if ($existing === null) {
            $inserted = $this->db->insert($this->table(), [
                'client_id' => $clientId,
                'idem_key' => $key,
                'state' => self::STATE_IN_FLIGHT,
                'fingerprint' => $fingerprint,
                'created_at' => (string) \current_time('mysql', 1),
                'updated_at' => (string) \current_time('mysql', 1),
                'expires_at' => gmdate('Y-m-d H:i:s', time() + $ttlSeconds),
            ]);
            if ($inserted !== false && (int) $this->db->rows_affected === 1) {
                return ['claimed' => true, 'existing' => null];
            }
            // Lost the insert race: the winner's row is authoritative.
            return ['claimed' => false, 'existing' => $this->get($clientId, $key)];
        }

        if (in_array($existing['state'], [self::STATE_IN_FLIGHT, self::STATE_UNKNOWN], true)) {
            $takeable = $existing['state'] === self::STATE_UNKNOWN || $this->isStale((string) $existing['updated_at']);
            if ($takeable) {
                // Compare-and-swap on the observed updated_at: exactly one
                // concurrent caller wins the takeover.
                $this->db->query($this->db->prepare(
                    "UPDATE {$this->table()} SET state = 'in_flight', updated_at = %s
                     WHERE client_id = %s AND idem_key = %s AND updated_at = %s",
                    \current_time('mysql', 1),
                    $clientId,
                    $key,
                    $existing['updated_at']
                ));
                if ((int) $this->db->rows_affected === 1) {
                    return ['claimed' => true, 'existing' => $existing];
                }
                return ['claimed' => false, 'existing' => $this->get($clientId, $key)];
            }
        }
        return ['claimed' => false, 'existing' => $existing];
    }

    /**
     * @return array<string, mixed>|null {state, fingerprint, resa_id,
     *         response, created_at, updated_at}
     */
    public function get(string $clientId, string $key): ?array
    {
        $row = $this->db->get_row($this->db->prepare(
            "SELECT * FROM {$this->table()}
             WHERE client_id = %s AND idem_key = %s AND expires_at >= %s",
            $clientId,
            $key,
            \current_time('mysql', 1)
        ), ARRAY_A);
        if (!is_array($row)) {
            return null;
        }
        return [
            'client_id' => (string) $row['client_id'],
            'idem_key' => (string) $row['idem_key'],
            'state' => (string) $row['state'],
            'fingerprint' => (string) $row['fingerprint'],
            'resa_id' => $row['resa_id'] === null ? null : (int) $row['resa_id'],
            'response' => $this->decodeResponse((string) ($row['response'] ?? '')),
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    /**
     * Record the terminal (or recovering) outcome of a claimed attempt.
     * Only affects rows still owned (state='in_flight'); a lost race leaves
     * the winner's record intact and returns false.
     *
     * @param array<string, mixed>|null $response recorded REST response body
     */
    public function mark(string $clientId, string $key, string $state, ?int $resaId, ?array $response): bool
    {
        $encoded = null;
        if ($response !== null) {
            $encoded = $this->encodeResponse($response);
            if ($encoded === null) {
                // Refuse to record an unserializable response as terminal:
                // leave the row owned-but-open so retry/recovery stays possible.
                return false;
            }
        }
        $now = (string) \current_time('mysql', 1);
        if ($encoded === null) {
            $this->db->query($this->db->prepare(
                "UPDATE {$this->table()}
                 SET state = %s, resa_id = %d, response = NULL, updated_at = %s
                 WHERE client_id = %s AND idem_key = %s AND state = 'in_flight'",
                $state,
                $resaId ?? 0,
                $now,
                $clientId,
                $key
            ));
        } else {
            $this->db->query($this->db->prepare(
                "UPDATE {$this->table()}
                 SET state = %s, resa_id = %d, response = %s, updated_at = %s
                 WHERE client_id = %s AND idem_key = %s AND state = 'in_flight'",
                $state,
                $resaId ?? 0,
                $encoded,
                $now,
                $clientId,
                $key
            ));
        }
        return (int) $this->db->rows_affected === 1;
    }

    /**
     * Drop a claim whose attempt never started (e.g. lock not acquired), so
     * the same key stays reusable. Never removes recorded outcomes.
     */
    public function release(string $clientId, string $key): void
    {
        $this->db->query($this->db->prepare(
            "DELETE FROM {$this->table()}
             WHERE client_id = %s AND idem_key = %s AND state = 'in_flight' AND response IS NULL",
            $clientId,
            $key
        ));
    }

    public function purgeExpired(): int
    {
        $this->db->query($this->db->prepare(
            "DELETE FROM {$this->table()} WHERE expires_at < %s",
            \current_time('mysql', 1)
        ));
        return (int) $this->db->rows_affected;
    }

    /**
     * @param string $updatedAt UTC MySQL datetime
     */
    private function isStale(string $updatedAt): bool
    {
        $updated = strtotime($updatedAt);
        return $updated === false || (time() - $updated) > self::STALE_SECONDS;
    }

    /**
     * Recorded responses contain one-time access tokens; encrypt at rest so
     * DB-level read access (backups, analytics replicas) cannot harvest
     * them (brief v2 §10). Key derives from wp_salt('auth') — wp-config
     * material, separate from database exposure.
     */
    private function encodeResponse(array $response): ?string
    {
        $json = json_encode($response, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return null;
        }
        if (!function_exists('sodium_crypto_secretbox')) {
            return (string) $json;
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $sealed = sodium_crypto_secretbox($json, $nonce, $this->secretKey());
        return 'v1:' . base64_encode($nonce . $sealed);
    }

    private function decodeResponse(string $stored): ?array
    {
        if ($stored === '') {
            return null;
        }
        $json = $stored;
        if (str_starts_with($stored, 'v1:') && function_exists('sodium_crypto_secretbox_open')) {
            $raw = base64_decode(substr($stored, 3), true);
            if ($raw === false) {
                return null;
            }
            $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $json = sodium_crypto_secretbox_open(
                substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                $nonce,
                $this->secretKey()
            );
            if ($json === false) {
                return null;
            }
        }
        $decoded = json_decode((string) $json, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function secretKey(): string
    {
        return hash('sha256', (string) \wp_salt('auth'), true);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function canonicalize(array $data): array
    {
        ksort($data);
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::canonicalize($value);
            }
        }
        return $data;
    }

    private function table(): string
    {
        return $this->db->prefix . 'hbook_ai_idempotency';
    }
}
