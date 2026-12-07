<?php
/**
 * Plugin Name: API for HBook
 * Description: AI-facing REST API over HBook — availability, pricing, quotes and quote-committed reservation creation.
 * Version: 0.8.0
 * Requires PHP: 8.0
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * Phases 1-3 of the api-for-hbook integration. Read endpoints call
 * HBook's public classes in-process; reservation creation goes through the
 * loopback adapter to HBook's own booking workflow behind the quote/commit
 * flow; the MCP endpoint and agentic discovery (ARD, OpenAPI) expose the
 * same REST surface to agents.
 *
 * @package HBookAiApi
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit; // Direct access not allowed.
}

require_once __DIR__ . '/includes/autoload.php';

// Capture listener : appends every HBook reservation insert
// to the capture table, in this request and in loopback sub-requests alike.
(new \HBookAiApi\CaptureStore())->hookReservations();

// Loopback ping responder used by the adapter's reachability probe.
\HBookAiApi\LoopbackAdapter::registerPingHandler();

// Sub-request locale (multilingual support): the booking handler hardcodes
// get_locale() into resa.lang — which selects the language of its emails —
// and into its localized strings. The loopback body carries the approved
// booking language in 'hbook-ai-locale'; filtering the locale is the only
// lever over both. SubRequestLocale scopes the override to that sub-request
// and whitelists it against the active languages — and guards against the
// getLanguages() -> get_locale() -> 'locale' filter recursion (fatal on
// plain front-end requests carrying the parameter). Wrapped in a closure so
// the instance stays local — no global variables.
(static function (): void {
    $subRequestLocale = new \HBookAiApi\SubRequestLocale(
        static fn (string $lang): ?string => (new \HBookAiApi\HBookBridge())->resolveLocale($lang)
    );
    add_filter('locale', static function (string $locale) use ($subRequestLocale): string {
        return $subRequestLocale->filter(
            $locale,
            sanitize_text_field(wp_unslash((string) ($_POST['hbook-ai-locale'] ?? ''))),
            sanitize_key(wp_unslash((string) ($_POST['action'] ?? ''))) === \HBookAiApi\LoopbackAdapter::CREATE_ACTION
        );
    }, 100); // after Polylang's own locale filter (priority 20)
})();


// Agentic discovery (ARD) and OAuth discovery (RFC 9728 protected
// resource metadata): /.well-known/... is front-end routing, not REST —
// rewrite rules + query vars + early template_redirect responders.
add_action('init', static function (): void {
    \HBookAiApi\ArdController::registerRewriteRules();
    \HBookAiApi\ProtectedResourceController::registerRewriteRules();
});
// The rules are persisted in the rewrite_rules option, which activation
// flushes — but plugin *updates* fire no activation hook. Self-heal once
// per version on admin requests so the well-known paths survive upgrades.
add_action('admin_init', static function (): void {
    $rulesVersion = (string) \get_option('hbook_ai_rules_version');
    if ($rulesVersion === \HBookAiApi\McpProtocol::SERVER_VERSION) {
        return;
    }
    \HBookAiApi\ArdController::registerRewriteRules();
    \HBookAiApi\ProtectedResourceController::registerRewriteRules();
    \flush_rewrite_rules();
    \update_option('hbook_ai_rules_version', \HBookAiApi\McpProtocol::SERVER_VERSION, false);
});
add_filter('query_vars', static function (array $vars): array {
    $vars[] = \HBookAiApi\ArdController::WELL_KNOWN_VAR;
    $vars[] = \HBookAiApi\ProtectedResourceController::WELL_KNOWN_VAR;
    return $vars;
});
add_action('template_redirect', static function (): void {
    (new \HBookAiApi\ArdController())->serveWellKnown();
    (new \HBookAiApi\ProtectedResourceController())->serveWellKnown();
}, 1); // before redirect_canonical

// TTL cleanup for quotes/idempotency/rate windows .
add_action(\HBookAiApi\Schema::CRON_HOOK, static function (): void {
    \HBookAiApi\Schema::purgeExpired();
});

// Plugin tables (idempotent; activation runs it too).
register_activation_hook(__FILE__, static function (): void {
    \HBookAiApi\Schema::install();
    // The /.well-known rewrites are stored in the rewrite_rules option.
    \HBookAiApi\ArdController::registerRewriteRules();
    \HBookAiApi\ProtectedResourceController::registerRewriteRules();
    \flush_rewrite_rules();
});

/**
 * Run the HBook compatibility check early so the failure reason can be
 * surfaced on wp-admin screens (admin_notices never fires during REST
 * requests, so the check must not live inside rest_api_init).
 */
add_action('plugins_loaded', static function (): void {
    $bridge = new \HBookAiApi\HBookBridge();
    try {
        $bridge->assertCompatible();
    } catch (\RuntimeException $error) {
        // Fail safe: register no REST routes ; tell the admin.
        add_action('admin_notices', static function () use ($error): void {
            echo '<div class="notice notice-error"><p>API for HBook  disabled: '
                . esc_html($error->getMessage())
                . '</p></div>';
        });
        return;
    }

    \HBookAiApi\Schema::installIfNeeded();

    add_action('rest_api_init', static function () use ($bridge): void {
        $auth = new \HBookAiApi\ApiKeyAuth();
        $guard = new \HBookAiApi\RequestGuard($auth);
        $quotes = new \HBookAiApi\QuoteStore();
        $idempotency = new \HBookAiApi\IdempotencyStore();
        $captures = new \HBookAiApi\CaptureStore();
        $tokens = new \HBookAiApi\TokenStore();
        $audit = new \HBookAiApi\AuditLog();

        (new \HBookAiApi\RestController($bridge, $auth))->registerRoutes();
        (new \HBookAiApi\McpController($auth, $guard))->registerRoutes();
        (new \HBookAiApi\ArdController())->registerRoutes();
        (new \HBookAiApi\ProtectedResourceController())->registerRoutes();

        $service = new \HBookAiApi\ReservationService(
            $bridge,
            $quotes,
            $idempotency,
            $captures,
            $tokens,
            $audit,
            new \HBookAiApi\LoopbackAdapter($bridge),
            new \HBookAiApi\QuoteCalculator($bridge)
        );
        (new \HBookAiApi\BookingController($bridge, $guard, $service))->registerRoutes();
    });
});

// CLI helpers for key lifecycle and token revocation.
if (defined('WP_CLI') && WP_CLI) {
    \WP_CLI::add_command('hbook-ai-key', new class {
        /**
         * Create an API key.
         *
         * ## OPTIONS
         *
         * [--scope=<scope>...]
         * : Key scope (read, quote, book); comma-separate or repeat for several. Default: read.
         *
         * [--client=<client>]
         * : Client label grouping keys under one identity; quotes and idempotency keys bind to it. Default: the key itself.
         *
         * ## EXAMPLES
         *
         *     wp hbook-ai-key create
         *     wp hbook-ai-key create --scope=quote,book --client=agent-1
         *     wp hbook-ai-key create --scope=quote --scope=book --client=agent-1
         *
         * @param array<int, string> $args
         * @param array<string, mixed> $assoc
         */
        public function create(array $args, array $assoc): void
        {
            $auth = new \HBookAiApi\ApiKeyAuth();
            $scopes = [];
            $collect = static function ($value) use (&$scopes): void {
                foreach (explode(',', (string) $value) as $scope) {
                    $scope = trim($scope);
                    if ($scope !== '') {
                        $scopes[] = $scope;
                    }
                }
            };
            foreach ((array) ($assoc['scope'] ?? []) as $value) {
                $collect($value);
            }
            // Older WP-CLI runtimes collapse repeated flags to the last
            // value before the command sees them; recover every --scope
            // occurrence from argv so `--scope=quote --scope=book` works
            // everywhere. CLI argv is slashed like every other superglobal
            // once WordPress is loaded, so unslash, then sanitize.
            $argv = array_map('sanitize_text_field', (array) wp_unslash((array) ($_SERVER['argv'] ?? [])));
            foreach ($argv as $arg) {
                if (is_string($arg) && str_starts_with($arg, '--scope=')) {
                    $collect(substr($arg, strlen('--scope=')));
                }
            }
            $scopes = array_values(array_unique($scopes));
            if ($scopes === []) {
                $scopes[] = \HBookAiApi\ApiKeyAuth::SCOPE_READ;
            }
            try {
                \WP_CLI::line($auth->createKey($scopes, (string) ($assoc['client'] ?? '')));
            } catch (\InvalidArgumentException $error) {
                \WP_CLI::error($error->getMessage());
            }
        }

        /**
         * Revoke an API key by plaintext value .
         *
         * ## OPTIONS
         *
         * <key>
         * : The plaintext key (hai_...) to revoke.
         *
         * ## EXAMPLES
         *
         *     wp hbook-ai-key revoke hai_abc123...
         *
         * @param array<int, string> $args
         * @param array<string, mixed> $assoc
         */
        public function revoke(array $args, array $assoc): void {
            $auth = new \HBookAiApi\ApiKeyAuth();
            if ($auth->revokeKey((string) ($args[0] ?? ''))) {
                \WP_CLI::success('Key revoked.');
            } else {
                \WP_CLI::error('Unknown key.');
            }
        }
    });

    \WP_CLI::add_command('hbook-ai-token', new class {
        /**
         * Revoke the reservation access token for a reservation.
         *
         * ## OPTIONS
         *
         * <resa_id>
         * : Numeric reservation id.
         *
         * ## EXAMPLES
         *
         *     wp hbook-ai-token revoke 42
         *
         * @param array<int, string> $args
         * @param array<string, mixed> $assoc
         */
        public function revoke(array $args, array $assoc): void
        {
            $resaId = (int) ($args[0] ?? 0);
            if ($resaId <= 0) {
                \WP_CLI::error('A numeric reservation id is required.');
            }
            (new \HBookAiApi\TokenStore())->revoke($resaId);
            \WP_CLI::success("Token for reservation {$resaId} revoked.");
        }
    });
}
