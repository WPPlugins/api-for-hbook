<?php
/**
 * Loopback adapter: drives HBook's own hb_create_resa() handler through an
 * internal HTTPS POST to admin-ajax.php (brief v2 §7).
 *
 * The handler runs in its own request lifecycle — its die() ends only the
 * sub-request, so every side effect (customer upsert, blocking, emails,
 * counters) happens exactly as on the website. The guest path needs no
 * cookies or nonces (docs/phase-0/02 §2.3); this class never sends
 * admin-branch keys (AdapterPayload guarantees that).
 *
 * Failure semantics (brief v2 §7.4):
 *   - wp_remote_post error or discarded response -> outcome unknown
 *     (return [null, message]); the caller must run capture-based recovery;
 *   - empty body -> invalid response (caller recovers, then fails safe);
 *   - JSON body -> AdapterResponse translation (caller-side).
 *
 * Test seams: 'hbook_ai_admin_ajax_url' rewrites the target URL (proxied or
 * containerized environments); 'hbook_ai_loopback_pre_request' can abort
 * before send; 'hbook_ai_loopback_response' can discard the response —
 * both used by the unknown-outcome tests.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

use WP_Error;

final class LoopbackAdapter
{
    public const PING_ACTION = 'hbook_ai_ping';
    public const CREATE_ACTION = 'hb_create_resa';
    public const OPTION_STATUS = 'hbook_ai_loopback_status';

    private HBookBridge $bridge;

    public function __construct(HBookBridge $bridge)
    {
        $this->bridge = $bridge;
    }

    /**
     * Register the ping responder used by probe() (guest-reachable, stateless).
     */
    public static function registerPingHandler(): void
    {
        $handler = static function (): void {
            echo 'pong';
            die;
        };
        \add_action('wp_ajax_' . self::PING_ACTION, $handler);
        \add_action('wp_ajax_nopriv_' . self::PING_ACTION, $handler);
    }

    /**
     * Target URL for the internal admin-ajax request (filterable).
     */
    public function adminAjaxUrl(): string
    {
        return (string) \apply_filters('hbook_ai_admin_ajax_url', \admin_url('admin-ajax.php'));
    }

    /**
     * Probe loopback reachability (brief v2 §3) and cache the verdict.
     */
    public function probe(): bool
    {
        $response = \wp_remote_post($this->adminAjaxUrl(), [
            'timeout' => 5,
            'body' => ['action' => self::PING_ACTION],
        ]);
        $ok = !\is_wp_error($response)
            && trim((string) \wp_remote_retrieve_body($response)) === 'pong';
        \update_option(self::OPTION_STATUS, $ok ? 'ok' : 'unreachable', false);
        return $ok;
    }

    /**
     * Send one booking attempt.
     *
     * @param array<string, string|list<string>> $body $_POST-shaped fields
     *        (AdapterPayload::build)
     * @param string $locale booking language (HBook stores it on the
     *        reservation; its emails select templates by it)
     * @return array{0: string|null, 1: string|null} [raw body, transport
     *         error message] — exactly one is non-null; both null mean the
     *         outcome is unknown and recovery must run
     */
    public function call(array $body, string $locale = ''): array
    {
        if ($locale !== '') {
            // Consumed by our own sub-request locale filter (the handler
            // hardcodes get_locale(); this is the only lever — see
            // docs/phase-2 language notes).
            $body['hbook-ai-locale'] = $locale;
        }

        // Failure-injection seams for the differential harness (unknown
        // outcome tests); inert unless explicitly enabled.
        if (\defined('HBOOK_AI_ENABLE_TEST_SEAMS')) {
            $pre = \apply_filters('hbook_ai_loopback_pre_request', null, $body);
            if ($pre instanceof WP_Error) {
                return [null, $pre->get_error_message()];
            }
        }

        $response = \wp_remote_post($this->adminAjaxUrl(), [
            'timeout' => 30,
            'body' => array_merge(['action' => self::CREATE_ACTION], $body),
        ]);
        if (\is_wp_error($response)) {
            return [null, $response->get_error_message()];
        }
        $raw = \wp_remote_retrieve_body($response);

        // Test seam: discard a successfully delivered response to simulate a
        // timeout after the sub-request already created the reservation.
        if (\defined('HBOOK_AI_ENABLE_TEST_SEAMS')) {
            $filtered = \apply_filters('hbook_ai_loopback_response', $raw, $body);
            if ($filtered === null) {
                return [null, 'simulated_response_loss'];
            }
            $raw = (string) $filtered;
        }
        return [$raw, null];
    }

    /**
     * Post-create read-back (brief v2 §7.3): the authoritative reservation
     * row as HBook stored it.
     *
     * @return array<string, mixed>|null
     */
    public function readBack(int $resaId): ?array
    {
        return $this->bridge->getResa($resaId);
    }
}
