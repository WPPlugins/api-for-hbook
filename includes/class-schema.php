<?php
/**
 * Plugin table schema (Phase 2 stores) and TTL cleanup.
 *
 * The integration owns six tables (brief v2 §7.4: quote store, idempotency
 * store, capture table, reservation tokens, audit log, rate-limit counters).
 * They are authoritative for quote/idempotency TTLs — never HBook rows.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

namespace HBookAiApi;

final class Schema
{
    public const CRON_HOOK = 'hbook_ai_daily_cleanup';

    /** Bump when the table definitions change; gates install() per request. */
    public const DB_VERSION = '3';

    public const OPTION_DB_VERSION = 'hbook_ai_db_version';

    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $prefix = $wpdb->prefix . 'hbook_ai_';
        $charset = $wpdb->get_charset_collate();

        \dbDelta(
            "CREATE TABLE {$prefix}quotes (
            quote_id varchar(40) NOT NULL,
            client_id varchar(64) NOT NULL,
            request longtext NOT NULL,
            snapshot longtext NOT NULL,
            state varchar(16) NOT NULL DEFAULT 'open',
            commit_key varchar(128) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            expires_at datetime NOT NULL,
            PRIMARY KEY  (quote_id),
            KEY client_id (client_id),
            KEY expires_at (expires_at)
        ) $charset;"
        );

        \dbDelta(
            "CREATE TABLE {$prefix}idempotency (
            client_id varchar(64) NOT NULL,
            idem_key varchar(128) NOT NULL,
            state varchar(16) NOT NULL,
            fingerprint char(64) NOT NULL,
            resa_id bigint(20) unsigned NULL,
            response longtext NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            expires_at datetime NOT NULL,
            PRIMARY KEY  (client_id, idem_key),
            KEY expires_at (expires_at)
        ) $charset;"
        );

        \dbDelta(
            "CREATE TABLE {$prefix}captures (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            resa_id bigint(20) unsigned NOT NULL DEFAULT 0,
            alphanum_id varchar(16) NOT NULL DEFAULT '',
            attempt_nonce varchar(64) NOT NULL DEFAULT '',
            resa_info longtext NOT NULL,
            captured_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY alphanum_id (alphanum_id),
            KEY captured_at (captured_at)
        ) $charset;"
        );

        \dbDelta(
            "CREATE TABLE {$prefix}tokens (
            resa_id bigint(20) unsigned NOT NULL,
            reference varchar(16) NOT NULL,
            token_hash char(64) NOT NULL,
            revoked tinyint(1) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            PRIMARY KEY  (resa_id),
            KEY reference (reference)
        ) $charset;"
        );

        \dbDelta(
            "CREATE TABLE {$prefix}audit (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            correlation_id varchar(64) NOT NULL DEFAULT '',
            client_id varchar(64) NOT NULL DEFAULT '',
            idem_key varchar(128) NOT NULL DEFAULT '',
            event varchar(32) NOT NULL,
            resa_id bigint(20) unsigned NOT NULL DEFAULT 0,
            payload longtext NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY correlation_id (correlation_id),
            KEY created_at (created_at)
        ) $charset;"
        );

        \dbDelta(
            "CREATE TABLE {$prefix}rate (
            bucket varchar(128) NOT NULL,
            window_start bigint(20) unsigned NOT NULL,
            hits int(10) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (bucket, window_start)
        ) $charset;"
        );

        if (!\wp_next_scheduled(self::CRON_HOOK)) {
            \wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK);
        }

        \update_option(self::OPTION_DB_VERSION, self::DB_VERSION, false);
    }

    /**
     * Per-request gate: dbDelta introspects every table — only run it when
     * the schema version changed (activation hook and upgrades).
     */
    public static function installIfNeeded(): void
    {
        if ((string) \get_option(self::OPTION_DB_VERSION) !== self::DB_VERSION) {
            self::install();
        }
    }

    /**
     * Drop every plugin table and option (uninstall only).
     */
    public static function uninstall(): void
    {
        global $wpdb;
        foreach (['quotes', 'idempotency', 'captures', 'tokens', 'audit', 'rate'] as $table) {
            $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}hbook_ai_{$table}");
        }
        \delete_option('hbook_ai_api_keys');
        \delete_option('hbook_ai_loopback_status');
        \delete_option('hbook_ai_rules_version');
        \delete_option(self::OPTION_DB_VERSION);
        \wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    /**
     * TTL cleanup for quotes, idempotency rows and rate windows, plus age
     * limits for captures and audit rows. Scheduled daily (the stores also
     * filter expired rows on read).
     */
    public static function purgeExpired(): void
    {
        global $wpdb;

        (new QuoteStore($wpdb))->purgeExpired();
        (new IdempotencyStore($wpdb))->purgeExpired();
        (new RateLimiter($wpdb))->purgeExpired();

        // Captures must outlive quote/idempotency TTLs (unknown-outcome
        // recovery reads them) — keep 30 days; audit rows 1 year.
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}hbook_ai_captures WHERE captured_at < %s",
            gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS)
        ));
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}hbook_ai_audit WHERE created_at < %s",
            gmdate('Y-m-d H:i:s', time() - 365 * DAY_IN_SECONDS)
        ));
    }
}
