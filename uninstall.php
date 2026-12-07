<?php
/**
 * Uninstall handler for API for HBook.
 *
 * Deleting the plugin removes everything it created (brief v2 §7.4 stores are
 * plugin-owned): the wp_hbook_ai_* tables (quotes, idempotency, captures,
 * tokens, audit, rate), its options (API keys, schema version, loopback
 * status) and the cleanup cron event. HBook's own data is never touched.
 *
 * Back up the database first if the audit trail matters — the audit and
 * capture tables are deleted together with the plugin.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

// WordPress only defines this while processing an actual uninstall.
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require_once __DIR__ . '/includes/autoload.php';

\HBookAiApi\Schema::uninstall();
