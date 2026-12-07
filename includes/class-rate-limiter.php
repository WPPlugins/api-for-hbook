<?php
/**
 * Fixed-window rate limiter (brief v2 §10: per API key and per IP, stricter
 * on /quotes and /reservations).
 *
 * Counters live in the plugin's rate table keyed by bucket + window start;
 * limits are supplied per call site (filterable at the REST layer).
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class RateLimiter
{
    private \wpdb $db;

    public function __construct(?\wpdb $db = null)
    {
        $this->db = $db ?? $GLOBALS['wpdb'];
    }

    /**
     * Count one request against a bucket; false when the limit is exceeded.
     *
     * @param string $bucket e.g. 'key:<hash>:book' or 'ip:203.0.113.1'
     */
    public function hit(string $bucket, int $limit, int $windowSeconds): bool
    {
        $windowSeconds = max(1, $windowSeconds);
        $windowStart = intdiv(time(), $windowSeconds) * $windowSeconds;

        $this->db->query($this->db->prepare(
            "INSERT INTO {$this->table()} (bucket, window_start, hits) VALUES (%s, %d, 1)
             ON DUPLICATE KEY UPDATE hits = hits + 1",
            $bucket,
            $windowStart
        ));
        $hits = (int) $this->db->get_var($this->db->prepare(
            "SELECT hits FROM {$this->table()} WHERE bucket = %s AND window_start = %d",
            $bucket,
            $windowStart
        ));
        return $hits <= $limit;
    }

    public function purgeExpired(): int
    {
        $this->db->query($this->db->prepare(
            "DELETE FROM {$this->table()} WHERE window_start < %d",
            time() - DAY_IN_SECONDS
        ));
        return (int) $this->db->rows_affected;
    }

    private function table(): string
    {
        return $this->db->prefix . 'hbook_ai_rate';
    }
}
